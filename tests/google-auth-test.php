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
        if (!is_array($status) || empty($status['setup_required']) || $status['google_client_id'] !== 'test-client-id' || empty($status['google_nonce'])) {
            throw new RuntimeException('El estado inicial no expone la configuración de Google correctamente.');
        }

        $configPath = tempnam(__DIR__, 'google-config-');
        if ($configPath === false) {
            throw new RuntimeException('No se pudo crear el archivo temporal de configuración de Google.');
        }
        try {
            if (file_put_contents($configPath, "<?php\nreturn ['google_client_id' => 'local-client-id'];\n") === false
                || googleClientId($configPath) !== 'local-client-id'
                || googleClientId($configPath . '.missing') !== 'test-client-id') {
                throw new RuntimeException('La configuración local de Google o su alternativa de entorno no se leyó correctamente.');
            }
        } finally {
            unlink($configPath);
        }

        $pdo = db();
        $columns = testTableColumns($pdo, 'users');
        $supplierColumns = testTableColumns($pdo, 'suppliers');
        if (($columns['email']['type'] ?? '') !== 'TEXT' || (int)($columns['email']['pk'] ?? 0) !== 1
            || isset($columns['id']) || isset($columns['name']) || isset($columns['google_sub']) || isset($columns['avatar_url']) || isset($columns['password_hash'])
            || isset($columns['created_at']) || !isset($columns['is_active']) || isset($supplierColumns['logo_mime']) || isset($supplierColumns['logo_data'])) {
            throw new RuntimeException('El esquema de autenticación o proveedores no se inicializó correctamente.');
        }
        $legacyUsers = new PDO('sqlite::memory:');
        $legacyUsers->exec('CREATE TABLE users (email TEXT PRIMARY KEY NOT NULL)');
        ensureUserActiveColumn($legacyUsers);
        ensureUserActiveColumn($legacyUsers);
        $legacyUsers->exec("INSERT INTO users(email) VALUES ('anterior@gmail.com')");
        if ((int)$legacyUsers->query("SELECT is_active FROM users WHERE email = 'anterior@gmail.com'")->fetchColumn() !== 1) {
            throw new RuntimeException('La migración debe mantener activas las cuentas existentes.');
        }
        $pdo->exec("ALTER TABLE users ADD COLUMN name TEXT NOT NULL DEFAULT ''");
        $pdo->prepare("INSERT INTO users(email, name, role_name) VALUES ('legacy@gmail.com', 'Nombre antiguo', 'Administrador')")->execute();
        removeUserNameColumn($pdo);
        removeUserNameColumn($pdo);
        $legacyAccount = $pdo->query("SELECT email, role_name FROM users WHERE email = 'legacy@gmail.com'")->fetch();
        if (isset(testTableColumns($pdo, 'users')['name']) || ($legacyAccount['email'] ?? '') !== 'legacy@gmail.com'
            || ($legacyAccount['role_name'] ?? '') !== 'Administrador') {
            throw new RuntimeException('La migración debe eliminar la columna de nombre de las cuentas existentes.');
        }
        $pdo->exec("DELETE FROM users WHERE email = 'legacy@gmail.com'");

        $claims = [
            'aud' => 'test-client-id',
            'iss' => 'https://accounts.google.com',
            'exp' => time() + 300,
            'email_verified' => 'true',
            'nonce' => 'session-nonce',
            'email' => 'admin@gmail.com',
            'sub' => 'google-admin-subject',
            'name' => 'Administradora Bodega',
            'picture' => 'https://lh3.googleusercontent.com/admin-avatar',
        ];
        $identity = validateGoogleClaims($claims, 'test-client-id', 'session-nonce');
        $adminId = resolveGoogleUser($pdo, $identity);
        if ($adminId !== $claims['email'] || resolveGoogleUser($pdo, $identity) !== $adminId) {
            throw new RuntimeException('No se creó o reutilizó correctamente la cuenta Google inicial.');
        }
        $publicAdmin = publicUser($pdo, $adminId, $identity);
        if (($publicAdmin['email'] ?? '') !== $claims['email'] || ($publicAdmin['name'] ?? '') !== $claims['name']
            || ($publicAdmin['avatar_url'] ?? '') !== $claims['picture']) {
            throw new RuntimeException('El perfil público debe conservar el nombre y avatar verificados de Google.');
        }
        $dashboardUsers = dashboardData($pdo)['users'];
        if (!isset($dashboardUsers[0]['email']) || array_key_exists('name', $dashboardUsers[0]) || array_key_exists('created_at', $dashboardUsers[0])) {
            throw new RuntimeException('La consulta de usuarios no debe incluir nombres ni created_at.');
        }
        $untrustedAvatar = validateGoogleClaims([...$claims, 'picture' => 'https://googleusercontent.com.example.org/avatar.png'], 'test-client-id', 'session-nonce');
        if ($untrustedAvatar['avatar_url'] !== null) {
            throw new RuntimeException('Se aceptó un avatar fuera del dominio de Google.');
        }

        $memberId = saveUser($pdo, ['email' => 'miembro@gmail.com']);
        if ($memberId !== 'miembro@gmail.com') {
            throw new RuntimeException('El acceso pendiente debe identificarse por correo.');
        }
        if ((int)publicUser($pdo, $memberId)['is_active'] !== 1) {
            throw new RuntimeException('Las cuentas nuevas deben estar activas por defecto.');
        }
        $memberIdentity = validateGoogleClaims([
            ...$claims,
            'email' => 'miembro@gmail.com',
            'sub' => 'google-member-subject',
        ], 'test-client-id', 'session-nonce');
        if (resolveGoogleUser($pdo, $memberIdentity) !== $memberIdentity['email']) {
            throw new RuntimeException('No se autorizó el acceso con el correo registrado.');
        }
        $_SESSION['user_email'] = $adminId;
        setUserActive($pdo, $memberId, false);
        if ((int)publicUser($pdo, $memberId)['is_active'] !== 0) {
            throw new RuntimeException('No se guardó el estado inactivo de la cuenta.');
        }
        try {
            resolveGoogleUser($pdo, $memberIdentity);
            throw new RuntimeException('Se permitió iniciar sesión a una cuenta inactiva.');
        } catch (ApiException $error) {
            if ($error->status !== 403) {
                throw $error;
            }
        }
        $_SESSION['user_email'] = $memberId;
        try {
            requireActiveUser($pdo);
            throw new RuntimeException('Se permitió continuar una sesión de una cuenta inactiva.');
        } catch (ApiException $error) {
            if ($error->status !== 403) {
                throw $error;
            }
        }
        saveRole($pdo, ['name' => 'Gestor de usuarios', 'permissions' => ['users']]);
        saveUser($pdo, ['email' => 'gestor@gmail.com', 'role_name' => 'Gestor de usuarios']);
        $_SESSION['user_email'] = 'gestor@gmail.com';
        try {
            setUserActive($pdo, $adminId, false);
            throw new RuntimeException('Se permitió desactivar al único administrador activo.');
        } catch (ApiException $error) {
            if ($error->status !== 409) {
                throw $error;
            }
        }
        $_SESSION['user_email'] = $adminId;
        try {
            setUserActive($pdo, $adminId, false);
            throw new RuntimeException('Se permitió desactivar la propia cuenta.');
        } catch (ApiException $error) {
            if ($error->status !== 409) {
                throw $error;
            }
        }
        setUserActive($pdo, $memberId, true);
        if (resolveGoogleUser($pdo, $memberIdentity) !== $memberIdentity['email']) {
            throw new RuntimeException('No se pudo restaurar el acceso de una cuenta reactivada.');
        }
        $memberLookup = $pdo->prepare('SELECT email FROM users WHERE email = ?');
        $memberLookup->execute(['miembro@gmail.com']);
        if ($memberLookup->fetchColumn() !== $memberIdentity['email']) {
            throw new RuntimeException('No se conservó el correo como clave primaria de la cuenta.');
        }
        $publicMember = publicUser($pdo, $memberIdentity['email'], $memberIdentity);
        if (($publicMember['name'] ?? '') !== $memberIdentity['name']) {
            throw new RuntimeException('El perfil público debe usar el nombre verificado recibido de Google.');
        }
        $_SESSION['user_email'] = $memberIdentity['email'];
        $updatedMemberEmail = saveUser($pdo, ['original_email' => $memberIdentity['email'], 'email' => 'miembro-actualizado@gmail.com']);
        if ($updatedMemberEmail !== 'miembro-actualizado@gmail.com' || (publicUser($pdo, $updatedMemberEmail)['email'] ?? '') !== $updatedMemberEmail) {
            throw new RuntimeException('Editar un usuario no actualizó su clave primaria de correo.');
        }
        if (($_SESSION['user_email'] ?? '') !== $updatedMemberEmail) {
            throw new RuntimeException('Editar el correo de la sesión activa no actualizó su identidad actual.');
        }

        foreach ([
            [...$claims, 'aud' => 'wrong-client-id'],
            [...$claims, 'email_verified' => 'false'],
            [...$claims, 'nonce' => 'wrong-session-nonce'],
            [...$claims, 'exp' => time() - 1],
            [...$claims, 'email' => 'admin@example.com'],
        ] as $invalidClaims) {
            try {
                validateGoogleClaims($invalidClaims, 'test-client-id', 'session-nonce');
                throw new RuntimeException('Se aceptó una identidad Google inválida.');
            } catch (ApiException $error) {
                if ($error->status !== 401) {
                    throw $error;
                }
            }
        }

        try {
            resolveGoogleUser($pdo, validateGoogleClaims([
                ...$claims,
                'email' => 'intruso@gmail.com',
                'sub' => 'google-unauthorized-subject',
            ], 'test-client-id', 'session-nonce'));
            throw new RuntimeException('Se permitió el acceso a un usuario no registrado.');
        } catch (ApiException $error) {
            if ($error->status !== 403) {
                throw $error;
            }
        }

        try {
            verifyGoogleCredential('not-a-google-token', 'session-nonce');
            throw new RuntimeException('Se aceptó un token Google malformado.');
        } catch (ApiException $error) {
            if ($error->status !== 401) {
                throw $error;
            }
        }

        $_SESSION['user_email'] = $adminId;
        try {
            deleteEntity($pdo, 'user', $adminId);
            throw new RuntimeException('Se permitió eliminar la cuenta con la sesión activa.');
        } catch (ApiException $error) {
            if (!str_contains($error->getMessage(), 'sesión abierta')) {
                throw $error;
            }
        }
        deleteEntity($pdo, 'user', $updatedMemberEmail);
        if (publicUser($pdo, $updatedMemberEmail) !== null) {
            throw new RuntimeException('No se pudo borrar un usuario por su correo.');
        }

        fwrite(STDOUT, "google-auth-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';