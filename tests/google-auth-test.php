<?php
declare(strict_types=1);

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

        $pdo = db();
        $columns = tableColumns($pdo, 'users');
        $supplierColumns = tableColumns($pdo, 'suppliers');
        if (($columns['email']['type'] ?? '') !== 'TEXT' || (int)($columns['email']['pk'] ?? 0) !== 1
            || isset($columns['id']) || isset($columns['name']) || isset($columns['google_sub']) || isset($columns['avatar_url']) || isset($columns['password_hash'])
            || isset($columns['created_at']) || isset($supplierColumns['logo_mime']) || isset($supplierColumns['logo_data'])) {
            throw new RuntimeException('El esquema de autenticación o proveedores no se inicializó correctamente.');
        }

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
        if (!isset($dashboardUsers[0]['email']) || array_key_exists('created_at', $dashboardUsers[0])) {
            throw new RuntimeException('La consulta de usuarios no debe incluir created_at.');
        }
        $untrustedAvatar = validateGoogleClaims([...$claims, 'picture' => 'https://googleusercontent.com.example.org/avatar.png'], 'test-client-id', 'session-nonce');
        if ($untrustedAvatar['avatar_url'] !== null) {
            throw new RuntimeException('Se aceptó un avatar fuera del dominio de Google.');
        }

        $memberId = saveUser($pdo, ['email' => 'miembro@gmail.com']);
        if ($memberId !== 'miembro@gmail.com') {
            throw new RuntimeException('El acceso pendiente debe identificarse por correo.');
        }
        $memberIdentity = validateGoogleClaims([
            ...$claims,
            'email' => 'miembro@gmail.com',
            'sub' => 'google-member-subject',
        ], 'test-client-id', 'session-nonce');
        if (resolveGoogleUser($pdo, $memberIdentity) !== $memberIdentity['email']) {
            throw new RuntimeException('No se autorizó el acceso con el correo registrado.');
        }
        $memberLookup = $pdo->prepare('SELECT email FROM users WHERE email = ?');
        $memberLookup->execute(['miembro@gmail.com']);
        if ($memberLookup->fetchColumn() !== $memberIdentity['email']) {
            throw new RuntimeException('No se conservó el correo como clave primaria de la cuenta.');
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

        $intermediate = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $intermediate->exec('CREATE TABLE users (id TEXT PRIMARY KEY NOT NULL, email TEXT NOT NULL COLLATE NOCASE UNIQUE, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $intermediate->exec("INSERT INTO users(id, email) VALUES ('old-google-sub', 'intermediate@gmail.com')");
        migrateGoogleUsers($intermediate);
        $intermediateColumns = tableColumns($intermediate, 'users');
        if (isset($intermediateColumns['id']) || (int)($intermediateColumns['email']['pk'] ?? 0) !== 1
            || isset($intermediateColumns['created_at'])
            || $intermediate->query('SELECT email FROM users')->fetchColumn() !== 'intermediate@gmail.com') {
            throw new RuntimeException('La migración del esquema anterior no convirtió el correo en clave primaria.');
        }

        $currentSchema = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $currentSchema->exec('CREATE TABLE users (email TEXT PRIMARY KEY COLLATE NOCASE NOT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $currentSchema->exec("INSERT INTO users(email) VALUES ('actual@gmail.com')");
        migrateGoogleUsers($currentSchema);
        $currentColumns = tableColumns($currentSchema, 'users');
        if (isset($currentColumns['created_at']) || $currentSchema->query('SELECT email FROM users')->fetchColumn() !== 'actual@gmail.com') {
            throw new RuntimeException('La migración no eliminó created_at de un esquema de usuarios vigente.');
        }

        $legacy = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $legacy->exec("CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, email TEXT NOT NULL COLLATE NOCASE UNIQUE, password_hash TEXT, google_sub TEXT UNIQUE, avatar_url TEXT, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)");
        $legacy->exec("INSERT INTO users(name, email, password_hash) VALUES ('Cuenta anterior', 'anterior@gmail.com', 'old-password-hash')");
        $legacy->exec("INSERT INTO users(name, email, google_sub, avatar_url) VALUES ('Cuenta vinculada', 'vinculada@gmail.com', 'legacy-google-sub', 'https://lh3.googleusercontent.com/old')");
        migrateGoogleUsers($legacy);
        $legacyColumns = tableColumns($legacy, 'users');
        $legacyUsers = $legacy->query('SELECT email FROM users ORDER BY email')->fetchAll();
        if (isset($legacyColumns['id']) || (int)($legacyColumns['email']['pk'] ?? 0) !== 1
            || isset($legacyColumns['created_at'])
            || isset($legacyColumns['password_hash']) || isset($legacyColumns['name']) || isset($legacyColumns['google_sub']) || isset($legacyColumns['avatar_url'])
            || ($legacyUsers[0]['email'] ?? '') !== 'anterior@gmail.com' || ($legacyUsers[1]['email'] ?? '') !== 'vinculada@gmail.com') {
            throw new RuntimeException('La migración no conservó las cuentas o no convirtió el esquema de usuarios.');
        }
        $legacyIdentity = validateGoogleClaims([...$claims, 'email' => 'anterior@gmail.com', 'sub' => 'migrated-google-sub'], 'test-client-id', 'session-nonce');
        if (resolveGoogleUser($legacy, $legacyIdentity) !== $legacyIdentity['email']
            || (publicUser($legacy, $legacyIdentity['email'], $legacyIdentity)['email'] ?? '') !== 'anterior@gmail.com') {
            throw new RuntimeException('La cuenta migrada sin identidad no se vinculó al iniciar sesión.');
        }

        $legacySuppliers = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $legacySuppliers->exec('PRAGMA foreign_keys = ON');
        $legacySuppliers->exec('CREATE TABLE suppliers (id INTEGER PRIMARY KEY, name TEXT NOT NULL, rif TEXT NOT NULL, logo_mime TEXT, logo_data BLOB, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $legacySuppliers->exec('CREATE TABLE purchases (id INTEGER PRIMARY KEY, business_id INTEGER NOT NULL REFERENCES suppliers(id))');
        $legacySuppliers->exec("INSERT INTO suppliers(name, rif, logo_mime, logo_data) VALUES ('Proveedor de prueba', 'J-123', 'image/png', X'89504E47')");
        $legacySuppliers->exec('INSERT INTO purchases(business_id) VALUES (1)');
        migrateSupplierLogos($legacySuppliers);
        $supplierColumns = tableColumns($legacySuppliers, 'suppliers');
        if ($legacySuppliers->query('SELECT COUNT(*) FROM suppliers s JOIN purchases p ON p.business_id = s.id')->fetchColumn() !== 1) {
            throw new RuntimeException('La migración de logos eliminó proveedores existentes.');
        }
        if (version_compare((string)$legacySuppliers->query('SELECT sqlite_version()')->fetchColumn(), '3.35.0', '>=')) {
            if (isset($supplierColumns['logo_mime']) || isset($supplierColumns['logo_data'])) {
                throw new RuntimeException('La migración no retiró las columnas de logos de SQLite.');
            }
        } elseif ((isset($supplierColumns['logo_mime']) && $legacySuppliers->query('SELECT logo_mime FROM suppliers')->fetchColumn() !== null)
            || (isset($supplierColumns['logo_data']) && $legacySuppliers->query('SELECT logo_data FROM suppliers')->fetchColumn() !== null)) {
            throw new RuntimeException('La migración no limpió los logos en una versión antigua de SQLite.');
        }

        fwrite(STDOUT, "google-auth-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';