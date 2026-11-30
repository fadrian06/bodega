<?php
declare(strict_types=1);

require __DIR__ . '/schema-test-helpers.php';

putenv('BODEGA_DB_PATH=:memory:');
putenv('GOOGLE_CLIENT_ID=test-client-id');
$_GET['action'] = 'status';
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();

register_shutdown_function(static function (): void {
    $body = ob_get_level() > 0 ? ob_get_clean() : '';

    try {
        $status = json_decode((string)$body, true);
        if (!is_array($status) || empty($status['setup_required'])) {
            throw new RuntimeException('La API no respondió el estado inicial esperado.');
        }

        $pdo = db();
        $columns = testTableColumns($pdo, 'users');
        if (!isset($columns['role_name'])) {
            throw new RuntimeException('La tabla users no contiene la asignación del rol.');
        }

        $legacy = new PDO('sqlite::memory:');
        $legacy->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $legacy->exec('PRAGMA foreign_keys = ON');
        $legacy->exec('CREATE TABLE roles (name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL, is_system INTEGER NOT NULL DEFAULT 0)');
        $legacy->exec('CREATE TABLE role_permissions (role_name TEXT NOT NULL REFERENCES roles(name) ON UPDATE CASCADE ON DELETE CASCADE, permission TEXT NOT NULL, PRIMARY KEY (role_name, permission))');
        $legacy->exec('CREATE TABLE users (email TEXT PRIMARY KEY COLLATE NOCASE NOT NULL)');
        $legacy->exec("INSERT INTO users(email) VALUES ('anterior@gmail.com')");
        ensureRoleSchema($legacy);
        ensureRoleSchema($legacy);
        if ($legacy->query('SELECT role_name FROM users')->fetchColumn() !== 'Administrador'
            || $legacy->query('PRAGMA foreign_key_check')->fetchAll() !== []) {
            throw new RuntimeException('La migración no asignó Administrador a las cuentas anteriores de forma idempotente.');
        }

        $permissions = rolePermissionCatalog();
        $adminRole = $pdo->query("SELECT name, is_system FROM roles WHERE name = 'Administrador'")->fetch();
        if (!$adminRole || (int)$adminRole['is_system'] !== 1
            || count(getRolePermissions($pdo, 'Administrador')) !== count($permissions)) {
            throw new RuntimeException('No se inicializó el rol Administrador con todos los permisos.');
        }

        $identity = ['email' => 'admin@gmail.com'];
        $adminEmail = resolveGoogleUser($pdo, $identity);
        $admin = publicUser($pdo, $adminEmail);
        if (($admin['role_name'] ?? '') !== 'Administrador') {
            throw new RuntimeException('La primera cuenta no recibió el rol Administrador.');
        }

        saveRole($pdo, ['name' => 'Operador', 'permissions' => ['products', 'fiados']]);
        $memberEmail = saveUser($pdo, ['email' => 'operador@gmail.com', 'role_name' => 'Operador']);
        $member = publicUser($pdo, $memberEmail);
        if (($member['role_name'] ?? '') !== 'Operador'
            || ($member['permissions'] ?? []) !== ['fiados', 'products']
            || !userHasPermission($pdo, $memberEmail, 'products')
            || userHasPermission($pdo, $memberEmail, 'users')) {
            throw new RuntimeException('La asignación y lectura de permisos del usuario no coinciden con el rol.');
        }

        $_SESSION['user_email'] = $memberEmail;
        requirePermission($pdo, 'products');
        try {
            requirePermission($pdo, 'roles');
            throw new RuntimeException('Se permitió una operación sin el permiso requerido.');
        } catch (ApiException $error) {
            if ($error->status !== 403) {
                throw $error;
            }
        }

        saveRole($pdo, ['original_name' => 'Operador', 'name' => 'Operador', 'permissions' => ['clients']]);
        if (userHasPermission($pdo, $memberEmail, 'products') || !userHasPermission($pdo, $memberEmail, 'clients')) {
            throw new RuntimeException('Los cambios de permisos del rol no se reflejaron en sus usuarios.');
        }
        $memberRecord = $pdo->query("SELECT role_name FROM users WHERE email = 'operador@gmail.com'")->fetchColumn();
        if ($memberRecord !== 'Operador') {
            throw new RuntimeException('La relación del usuario se perdió al actualizar los permisos del rol.');
        }

        saveRole($pdo, ['original_name' => 'Operador', 'name' => 'Cajero', 'permissions' => ['clients']]);
        if ($pdo->query("SELECT role_name FROM users WHERE email = 'operador@gmail.com'")->fetchColumn() !== 'Cajero'
            || !userHasPermission($pdo, $memberEmail, 'clients')) {
            throw new RuntimeException('Renombrar el rol no conservó la asignación del usuario.');
        }
        try {
            ensureDelegatedPermissions($pdo, ['users']);
            throw new RuntimeException('Se permitió delegar un permiso que el usuario no tiene.');
        } catch (ApiException $error) {
            if ($error->status !== 403) {
                throw $error;
            }
        }

        try {
            deleteEntity($pdo, 'role', 'Cajero');
            throw new RuntimeException('Se eliminó un rol que todavía está asignado.');
        } catch (ApiException $error) {
            if ($error->status !== 409) {
                throw $error;
            }
        }

        try {
            saveRole($pdo, ['original_name' => 'Administrador', 'name' => 'Administrador', 'permissions' => []]);
            throw new RuntimeException('Se permitió retirar permisos al rol Administrador protegido.');
        } catch (ApiException) {
        }

        try {
            saveUser($pdo, ['original_email' => $adminEmail, 'email' => $adminEmail, 'role_name' => 'Operador']);
            throw new RuntimeException('Se permitió retirar el único rol administrador.');
        } catch (ApiException) {
        }

        saveRole($pdo, ['name' => 'Temporal', 'permissions' => ['dashboard']]);
        deleteEntity($pdo, 'role', 'Temporal');
        $data = dashboardData($pdo);
        if (($data['roles'][0]['name'] ?? '') !== 'Administrador'
            || ($data['users'][0]['role_name'] ?? '') !== 'Administrador') {
            throw new RuntimeException('La respuesta de datos no incluye roles y asignaciones.');
        }
        $restricted = filterDashboardData($data, ['dashboard', 'products']);
        if (!isset($restricted['dashboard']) || $restricted['purchases'] !== [] || $restricted['users'] !== []
            || !array_key_exists('products', $restricted) || !array_key_exists('categories', $restricted)) {
            throw new RuntimeException('El filtrado de datos no coincide con los permisos de sección.');
        }

        fwrite(STDOUT, "roles-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';