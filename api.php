<?php
declare(strict_types=1);

if (PHP_VERSION_ID < 80428) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'error' => 'La API requiere PHP 8.4.28 o superior.',
        'php_version' => PHP_VERSION,
    ], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$cookiePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') ?: '/';
session_name('bodega_session');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => $cookiePath,
    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

final class ApiException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}

function respond(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function ensureProductionMilkQuantityColumn(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $column = $pdo->query("SHOW COLUMNS FROM productions LIKE 'milk_quantity'")->fetch();
        if (!$column) {
            $pdo->exec('ALTER TABLE productions ADD COLUMN milk_quantity DOUBLE NOT NULL DEFAULT 0');
        }
        $pdo->exec("INSERT IGNORE INTO products(name, fiado_price_usd, sale_price_usd) VALUES ('Leche', 0, 0), ('Queso', 0, 0)");
        return;
    }

    $columns = $pdo->query('PRAGMA table_info(productions)')->fetchAll();
    if (!in_array('milk_quantity', array_column($columns, 'name'), true)) {
        $pdo->exec('ALTER TABLE productions ADD COLUMN milk_quantity REAL NOT NULL DEFAULT 0');
    }
    $pdo->exec("INSERT OR IGNORE INTO products(name, fiado_price_usd, sale_price_usd) VALUES ('Leche', 0, 0), ('Queso', 0, 0)");
}

function ensureProductCategoryColumn(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $column = $pdo->query("SHOW COLUMNS FROM products LIKE 'category'")->fetch();
        if (!$column) {
            $pdo->exec("ALTER TABLE products ADD COLUMN category VARCHAR(100) NOT NULL DEFAULT ''");
        }
        return;
    }

    $columns = $pdo->query('PRAGMA table_info(products)')->fetchAll();
    if (!in_array('category', array_column($columns, 'name'), true)) {
        $pdo->exec("ALTER TABLE products ADD COLUMN category TEXT NOT NULL DEFAULT ''");
    }
}

function ensureProductPricingColumns(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $columns = array_column($pdo->query('SHOW COLUMNS FROM products')->fetchAll(), 'Field');
        $hasLegacyPrice = in_array('price_usd', $columns, true);
        $hasFiadoPrice = in_array('fiado_price_usd', $columns, true);
        $copyLegacySalePrice = $hasLegacyPrice;
        if ($hasLegacyPrice && !$hasFiadoPrice) {
            $pdo->exec('ALTER TABLE products CHANGE COLUMN price_usd fiado_price_usd DOUBLE NOT NULL DEFAULT 0');
            $hasFiadoPrice = true;
            $hasLegacyPrice = false;
            $copyLegacySalePrice = true;
        }
        if (!$hasFiadoPrice) {
            $pdo->exec('ALTER TABLE products ADD COLUMN fiado_price_usd DOUBLE NOT NULL DEFAULT 0');
        }
        if (!in_array('sale_price_usd', $columns, true)) {
            $pdo->exec('ALTER TABLE products ADD COLUMN sale_price_usd DOUBLE NOT NULL DEFAULT 0');
        }
        if ($copyLegacySalePrice) {
            $sourceColumn = $hasLegacyPrice ? 'price_usd' : 'fiado_price_usd';
            $pdo->exec("UPDATE products SET sale_price_usd = {$sourceColumn}");
        }
        if ($hasLegacyPrice) {
            $pdo->exec('ALTER TABLE products DROP COLUMN price_usd');
        }

        $columns = array_column($pdo->query('SHOW COLUMNS FROM fiado_items')->fetchAll(), 'Field');
        if (in_array('product_price_usd', $columns, true)) {
            if (in_array('product_fiado_price_usd', $columns, true)) {
                $pdo->exec('UPDATE fiado_items SET product_fiado_price_usd = product_price_usd');
                $pdo->exec('ALTER TABLE fiado_items DROP COLUMN product_price_usd');
            } else {
                $pdo->exec('ALTER TABLE fiado_items CHANGE COLUMN product_price_usd product_fiado_price_usd DOUBLE NOT NULL');
            }
        }
        return;
    }

    $columns = array_column($pdo->query('PRAGMA table_info(products)')->fetchAll(), 'name');
    $hasLegacyPrice = in_array('price_usd', $columns, true);
    $hasFiadoPrice = in_array('fiado_price_usd', $columns, true);
    $copyLegacySalePrice = $hasLegacyPrice;
    if ($hasLegacyPrice && !$hasFiadoPrice) {
        $pdo->exec('ALTER TABLE products RENAME COLUMN price_usd TO fiado_price_usd');
        $hasFiadoPrice = true;
        $hasLegacyPrice = false;
        $copyLegacySalePrice = true;
    }
    if (!$hasFiadoPrice) {
        $pdo->exec('ALTER TABLE products ADD COLUMN fiado_price_usd REAL NOT NULL DEFAULT 0');
    }
    if (!in_array('sale_price_usd', $columns, true)) {
        $pdo->exec('ALTER TABLE products ADD COLUMN sale_price_usd REAL NOT NULL DEFAULT 0');
    }
    if ($copyLegacySalePrice) {
        $sourceColumn = $hasLegacyPrice ? 'price_usd' : 'fiado_price_usd';
        $pdo->exec("UPDATE products SET sale_price_usd = {$sourceColumn}");
    }
    if ($hasLegacyPrice) {
        $pdo->exec('ALTER TABLE products DROP COLUMN price_usd');
    }

    $columns = array_column($pdo->query('PRAGMA table_info(fiado_items)')->fetchAll(), 'name');
    if (in_array('product_price_usd', $columns, true)) {
        if (in_array('product_fiado_price_usd', $columns, true)) {
            $pdo->exec('UPDATE fiado_items SET product_fiado_price_usd = product_price_usd');
            $pdo->exec('ALTER TABLE fiado_items DROP COLUMN product_price_usd');
        } else {
            $pdo->exec('ALTER TABLE fiado_items RENAME COLUMN product_price_usd TO product_fiado_price_usd');
        }
    }
}

function localConfig(?string $configPath = null): array
{
    $configPath ??= __DIR__ . '/storage/config.local.php';
    if (!is_file($configPath)) {
        return [];
    }

    $config = require $configPath;
    return is_array($config) ? $config : [];
}

function initializeSqliteSchema(PDO $pdo): void
{
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS users (
            email TEXT PRIMARY KEY COLLATE NOCASE NOT NULL
        );
        CREATE TABLE IF NOT EXISTS app_settings (
            setting_key TEXT PRIMARY KEY NOT NULL,
            setting_value TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS suppliers (
            rif TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
            name TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS clients (
            nickname TEXT PRIMARY KEY COLLATE NOCASE NOT NULL
        );
        CREATE TABLE IF NOT EXISTS products (
            name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
            fiado_price_usd REAL NOT NULL DEFAULT 0,
            sale_price_usd REAL NOT NULL DEFAULT 0,
            category TEXT NOT NULL DEFAULT ''
        );
        CREATE TABLE IF NOT EXISTS product_opening_stocks (
            product_name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE CASCADE,
            quantity REAL NOT NULL CHECK(quantity >= 0)
        );
        CREATE TABLE IF NOT EXISTS purchases (
            id TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
            supplier_rif TEXT NOT NULL REFERENCES suppliers(rif) ON UPDATE CASCADE ON DELETE RESTRICT,
            date TEXT NOT NULL,
            time TEXT NOT NULL,
            exchange_rate REAL NOT NULL,
            customer_name TEXT NOT NULL,
            vat_usd REAL NOT NULL DEFAULT 0
        );
        CREATE TABLE IF NOT EXISTS purchase_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            purchase_id TEXT NOT NULL REFERENCES purchases(id) ON UPDATE CASCADE ON DELETE CASCADE,
            product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            quantity REAL NOT NULL,
            subtotal REAL NOT NULL,
            currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS'))
        );
        CREATE TABLE IF NOT EXISTS purchase_payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            purchase_id TEXT NOT NULL REFERENCES purchases(id) ON UPDATE CASCADE ON DELETE CASCADE,
            amount REAL NOT NULL,
            currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS')),
            exchange_rate REAL NOT NULL,
            paid_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS fiados (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            client_nickname TEXT NOT NULL REFERENCES clients(nickname) ON UPDATE CASCADE ON DELETE RESTRICT,
            date TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS fiado_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            fiado_id INTEGER NOT NULL REFERENCES fiados(id) ON DELETE CASCADE,
            product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            quantity REAL NOT NULL,
            product_fiado_price_usd REAL NOT NULL
        );
        CREATE TABLE IF NOT EXISTS fiado_payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            fiado_id INTEGER NOT NULL REFERENCES fiados(id) ON DELETE CASCADE,
            amount REAL NOT NULL,
            currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS')),
            exchange_rate REAL NOT NULL,
            paid_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS productions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            date TEXT NOT NULL,
            quantity REAL NOT NULL,
            cost REAL NOT NULL,
            currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS')),
            exchange_rate REAL NOT NULL DEFAULT 0,
            milk_quantity REAL NOT NULL DEFAULT 0
        );
        CREATE TABLE IF NOT EXISTS stock_withdrawals (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            date TEXT NOT NULL,
            quantity REAL NOT NULL CHECK(quantity > 0),
            reason TEXT NOT NULL CHECK(reason IN ('personal', 'gift'))
        );
        SQL);
    $pdo->exec("INSERT OR IGNORE INTO app_settings(setting_key, setting_value) VALUES ('brand_name', 'la bodeguita')");
    ensureProductPricingColumns($pdo);
    ensureProductionMilkQuantityColumn($pdo);
    ensureProductCategoryColumn($pdo);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_purchases_date ON purchases(date)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_fiados_date ON fiados(date)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_productions_date ON productions(date)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_productions_product ON productions(product_name)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_stock_withdrawals_date ON stock_withdrawals(date)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_stock_withdrawals_product ON stock_withdrawals(product_name)');
}

function initializeMysqlSchema(PDO $pdo): void
{
    $tables = [
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS users (
                email VARCHAR(180) NOT NULL,
                PRIMARY KEY (email)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS app_settings (
                setting_key VARCHAR(64) NOT NULL,
                setting_value VARCHAR(255) NOT NULL,
                PRIMARY KEY (setting_key)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS suppliers (
                rif VARCHAR(40) NOT NULL,
                name VARCHAR(180) NOT NULL,
                PRIMARY KEY (rif)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS clients (
                nickname VARCHAR(80) NOT NULL,
                PRIMARY KEY (nickname)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS products (
                name VARCHAR(180) NOT NULL,
                fiado_price_usd DOUBLE NOT NULL DEFAULT 0,
                sale_price_usd DOUBLE NOT NULL DEFAULT 0,
                category VARCHAR(100) NOT NULL DEFAULT '',
                PRIMARY KEY (name)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS product_opening_stocks (
                product_name VARCHAR(180) NOT NULL,
                quantity DOUBLE NOT NULL,
                PRIMARY KEY (product_name),
                CONSTRAINT fk_product_opening_stocks_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS purchases (
                id VARCHAR(60) NOT NULL,
                supplier_rif VARCHAR(40) NOT NULL,
                date DATE NOT NULL,
                time VARCHAR(5) NOT NULL,
                exchange_rate DOUBLE NOT NULL,
                customer_name VARCHAR(180) NOT NULL,
                vat_usd DOUBLE NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                KEY idx_purchases_date (date),
                CONSTRAINT fk_purchases_supplier FOREIGN KEY (supplier_rif) REFERENCES suppliers(rif) ON UPDATE CASCADE ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS purchase_items (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                purchase_id VARCHAR(60) NOT NULL,
                product_name VARCHAR(180) NOT NULL,
                quantity DOUBLE NOT NULL,
                subtotal DOUBLE NOT NULL,
                currency VARCHAR(3) NOT NULL,
                PRIMARY KEY (id),
                KEY idx_purchase_items_purchase (purchase_id),
                CONSTRAINT fk_purchase_items_purchase FOREIGN KEY (purchase_id) REFERENCES purchases(id) ON UPDATE CASCADE ON DELETE CASCADE,
                CONSTRAINT fk_purchase_items_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS purchase_payments (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                purchase_id VARCHAR(60) NOT NULL,
                amount DOUBLE NOT NULL,
                currency VARCHAR(3) NOT NULL,
                exchange_rate DOUBLE NOT NULL,
                paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_purchase_payments_purchase (purchase_id),
                CONSTRAINT fk_purchase_payments_purchase FOREIGN KEY (purchase_id) REFERENCES purchases(id) ON UPDATE CASCADE ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS fiados (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                client_nickname VARCHAR(80) NOT NULL,
                date DATE NOT NULL,
                PRIMARY KEY (id),
                KEY idx_fiados_date (date),
                CONSTRAINT fk_fiados_client FOREIGN KEY (client_nickname) REFERENCES clients(nickname) ON UPDATE CASCADE ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS fiado_items (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                fiado_id BIGINT UNSIGNED NOT NULL,
                product_name VARCHAR(180) NOT NULL,
                quantity DOUBLE NOT NULL,
                product_fiado_price_usd DOUBLE NOT NULL,
                PRIMARY KEY (id),
                KEY idx_fiado_items_fiado (fiado_id),
                CONSTRAINT fk_fiado_items_fiado FOREIGN KEY (fiado_id) REFERENCES fiados(id) ON DELETE CASCADE,
                CONSTRAINT fk_fiado_items_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS fiado_payments (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                fiado_id BIGINT UNSIGNED NOT NULL,
                amount DOUBLE NOT NULL,
                currency VARCHAR(3) NOT NULL,
                exchange_rate DOUBLE NOT NULL,
                paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_fiado_payments_fiado (fiado_id),
                CONSTRAINT fk_fiado_payments_fiado FOREIGN KEY (fiado_id) REFERENCES fiados(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS productions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                product_name VARCHAR(180) NOT NULL,
                date DATE NOT NULL,
                quantity DOUBLE NOT NULL,
                cost DOUBLE NOT NULL,
                currency VARCHAR(3) NOT NULL,
                exchange_rate DOUBLE NOT NULL DEFAULT 0,
                milk_quantity DOUBLE NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                KEY idx_productions_date (date),
                KEY idx_productions_product (product_name),
                CONSTRAINT fk_productions_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS stock_withdrawals (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                product_name VARCHAR(180) NOT NULL,
                date DATE NOT NULL,
                quantity DOUBLE NOT NULL,
                reason VARCHAR(16) NOT NULL,
                PRIMARY KEY (id),
                KEY idx_stock_withdrawals_date (date),
                KEY idx_stock_withdrawals_product (product_name),
                CONSTRAINT fk_stock_withdrawals_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
    ];

    foreach ($tables as $table) {
        $pdo->exec($table);
    }
    $pdo->exec("INSERT IGNORE INTO app_settings(setting_key, setting_value) VALUES ('brand_name', 'la bodeguita')");
    ensureProductPricingColumns($pdo);
    ensureProductionMilkQuantityColumn($pdo);
    ensureProductCategoryColumn($pdo);
}

function db(): PDO
{
    static $pdo;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $config = localConfig();
    $database = is_array($config['database'] ?? null) ? $config['database'] : [];
    $dsn = trim((string)(getenv('BODEGA_DB_DSN') ?: ($database['dsn'] ?? '')));
    $configuredDriver = trim((string)(getenv('BODEGA_DB_DRIVER') ?: ($database['driver'] ?? '')));
    $driver = strtolower($configuredDriver !== '' ? $configuredDriver : ($dsn !== '' ? (string)strstr($dsn, ':', true) : 'sqlite'));

    if ($driver === 'mysql') {
        if ($dsn === '') {
            $host = trim((string)(getenv('BODEGA_DB_HOST') ?: ($database['host'] ?? '')));
            $name = trim((string)(getenv('BODEGA_DB_NAME') ?: ($database['name'] ?? '')));
            $port = (int)(getenv('BODEGA_DB_PORT') ?: ($database['port'] ?? 3306));
            $charset = trim((string)($database['charset'] ?? 'utf8mb4'));
            if ($host === '' || $name === '' || $port < 1 || !preg_match('/\A[a-zA-Z0-9_]+\z/', $charset)) {
                throw new RuntimeException('La configuración de conexión MySQL está incompleta.');
            }
            $dsn = "mysql:host={$host};port={$port};dbname={$name};charset={$charset}";
        }
        $username = (string)(getenv('BODEGA_DB_USER') ?: ($database['username'] ?? ''));
        $password = (string)(getenv('BODEGA_DB_PASSWORD') ?: ($database['password'] ?? ''));
    } elseif ($driver === 'sqlite') {
        $databasePath = getenv('BODEGA_DB_PATH') ?: ($database['path'] ?? __DIR__ . '/storage/bodega.sqlite');
        $dsn = $dsn !== '' ? $dsn : 'sqlite:' . $databasePath;
        $username = null;
        $password = null;
    } else {
        throw new RuntimeException('El controlador de base de datos configurado no es compatible.');
    }

    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if ($driver === 'sqlite') {
        initializeSqliteSchema($pdo);
    } else {
        initializeMysqlSchema($pdo);
    }

    return $pdo;
}

function getBrandName(PDO $pdo): string
{
    $stmt = $pdo->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'brand_name'");
    $stmt->execute();
    $name = $stmt->fetchColumn();
    return is_string($name) && trim($name) !== '' ? $name : 'la bodeguita';
}

function saveBrandName(PDO $pdo, array $data): string
{
    $name = text($data, 'name', 80);
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $stmt = $pdo->prepare("INSERT INTO app_settings(setting_key, setting_value) VALUES ('brand_name', ?) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
    } else {
        $stmt = $pdo->prepare("INSERT INTO app_settings(setting_key, setting_value) VALUES ('brand_name', ?) ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value");
    }
    $stmt->execute([$name]);
    return $name;
}

function googleClientId(?string $configPath = null): string
{
    $config = localConfig($configPath);
    $clientId = $config['google_client_id'] ?? null;
    if (is_string($clientId) && trim($clientId) !== '') {
        return trim($clientId);
    }

    return trim((string)(getenv('GOOGLE_CLIENT_ID') ?: ''));
}

function validateGoogleClaims(array $claims, string $clientId, string $expectedNonce): array
{
    $email = strtolower(trim((string)($claims['email'] ?? '')));
    $issuer = (string)($claims['iss'] ?? '');
    $expiresAt = $claims['exp'] ?? null;
    $emailVerified = filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if ($clientId === '' || $expectedNonce === '' || !hash_equals($clientId, (string)($claims['aud'] ?? ''))
        || !in_array($issuer, ['accounts.google.com', 'https://accounts.google.com'], true)
        || !is_numeric($expiresAt) || (int)$expiresAt <= time()
        || !hash_equals($expectedNonce, (string)($claims['nonce'] ?? ''))
        || !$emailVerified || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || !preg_match('/@gmail\.com$/i', $email)
        || trim((string)($claims['sub'] ?? '')) === '') {
        throw new ApiException('No se pudo verificar una cuenta de Google autorizada.', 401);
    }

    $name = trim((string)($claims['name'] ?? ''));
    if ($name === '') {
        $name = strstr($email, '@', true) ?: $email;
    }
    if (mb_strlen($name) > 180) {
        $name = mb_substr($name, 0, 180);
    }

    $picture = $claims['picture'] ?? null;
    $avatarUrl = null;
    if (is_string($picture) && strlen($picture) <= 2048 && filter_var($picture, FILTER_VALIDATE_URL)) {
        $parts = parse_url($picture);
        if (is_array($parts)) {
            $host = strtolower((string)($parts['host'] ?? ''));
            if (($parts['scheme'] ?? '') === 'https'
                && preg_match('/\A(?:[a-z0-9-]+\.)*googleusercontent\.com\z/i', $host)
                && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port'])) {
                $avatarUrl = $picture;
            }
        }
    }

    return ['sub' => (string)$claims['sub'], 'email' => $email, 'name' => $name, 'avatar_url' => $avatarUrl];
}

function verifyGoogleCredential(string $credential, string $expectedNonce): array
{
    $clientId = googleClientId();
    if ($clientId === '') {
        throw new ApiException('La autenticación con Google no está configurada en el servidor.', 503);
    }
    if ($credential === '' || strlen($credential) > 20000 || !preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $credential)) {
        throw new ApiException('La credencial de Google no es válida.', 401);
    }

    $url = 'https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($credential);
    $context = stream_context_create(['http' => [
        'method' => 'GET',
        'timeout' => 8,
        'ignore_errors' => true,
        'header' => "Accept: application/json\r\n",
    ]]);
    $response = @file_get_contents($url, false, $context);
    if ($response === false) {
        throw new ApiException('No se pudo contactar a Google para verificar tu cuenta. Inténtalo nuevamente.', 503);
    }
    $claims = json_decode($response, true);
    if (!is_array($claims)) {
        throw new ApiException('Google rechazó la credencial enviada.', 401);
    }
    $segments = explode('.', $credential);
    $payload = strtr($segments[1], '-_', '+/');
    $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);
    $tokenClaims = json_decode(base64_decode($payload, true) ?: '', true);
    if (!is_array($tokenClaims)) {
        throw new ApiException('La credencial de Google no es válida.', 401);
    }
    $claims['nonce'] = $tokenClaims['nonce'] ?? '';
    return validateGoogleClaims($claims, $clientId, $expectedNonce);
}

function resolveGoogleUser(PDO $pdo, array $identity): string
{
    $pdo->beginTransaction();
    try {
        $byEmail = $pdo->prepare('SELECT email FROM users WHERE email = ?');
        $byEmail->execute([$identity['email']]);
        $email = $byEmail->fetchColumn();
        if ($email !== false) {
            $pdo->commit();
            return (string)$email;
        }

        if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() !== 0) {
            throw new ApiException('Esta cuenta de Google no tiene acceso a la bodega. Pide al administrador que la agregue.', 403);
        }

        $insert = $pdo->prepare('INSERT INTO users(email) VALUES (?)');
        $insert->execute([$identity['email']]);
        $pdo->commit();
        return (string)$identity['email'];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function input(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (str_contains($contentType, 'application/json')) {
        $decoded = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($decoded)) {
            throw new ApiException('El contenido enviado no es válido.');
        }
        return $decoded;
    }
    return $_POST;
}

function text(array $data, string $key, int $maxLength = 180, bool $required = true): string
{
    $value = trim((string)($data[$key] ?? ''));
    if ($required && $value === '') {
        throw new ApiException('Completa todos los campos obligatorios.');
    }
    if (mb_strlen($value) > $maxLength) {
        throw new ApiException('Uno de los campos supera el máximo permitido.');
    }
    return $value;
}

function numberValue(array $data, string $key, float $minimum, ?float $maximum = null): float
{
    $raw = $data[$key] ?? null;
    if (!is_numeric($raw)) {
        throw new ApiException('Revisa los valores numéricos ingresados.');
    }
    $value = (float)$raw;
    if (!is_finite($value) || $value < $minimum || ($maximum !== null && $value > $maximum)) {
        throw new ApiException('Uno de los valores numéricos está fuera del rango permitido.');
    }
    return $value;
}

function optionalNumberValue(array $data, string $key, float $minimum, ?float $maximum = null): ?float
{
    $raw = $data[$key] ?? null;
    if ($raw === null || (is_string($raw) && trim($raw) === '')) {
        return null;
    }
    return numberValue($data, $key, $minimum, $maximum);
}

function decimalInput(mixed $value): mixed
{
    if (!is_string($value)) {
        return $value;
    }
    $value = trim($value);
    if (str_contains($value, ',') && str_contains($value, '.')) {
        throw new ApiException('Revisa los valores numéricos ingresados.');
    }
    return str_replace(',', '.', $value);
}

function validDate(array $data, string $key, bool $required = true): string
{
    $value = text($data, $key, 10, $required);
    if ($value === '' && !$required) {
        return '';
    }
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value) {
        throw new ApiException('La fecha indicada no es válida.');
    }
    return $value;
}

function requireAuth(): void
{
    if (empty($_SESSION['user_email'])) {
        throw new ApiException('Tu sesión ha expirado. Inicia sesión nuevamente.', 401);
    }
}

function verifyCsrf(): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) {
        throw new ApiException('La sesión de seguridad expiró. Recarga la página e inténtalo otra vez.', 419);
    }
}

function makeCsrf(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function publicUser(PDO $pdo, string $email, array $profile = []): ?array
{
    $stmt = $pdo->prepare('SELECT email FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    if (!$user) {
        return null;
    }
    $userEmail = (string)$user['email'];
    $name = trim((string)($profile['name'] ?? ''));
    return [
        'email' => $userEmail,
        'name' => $name !== '' ? $name : (strstr($userEmail, '@', true) ?: $userEmail),
        'avatar_url' => is_string($profile['avatar_url'] ?? null) ? $profile['avatar_url'] : null,
    ];
}

function dashboardData(PDO $pdo): array
{
    $suppliers = $pdo->query('SELECT rif AS id, name, rif FROM suppliers ORDER BY name')->fetchAll();
    $clients = $pdo->query('SELECT nickname AS id, nickname FROM clients ORDER BY nickname')->fetchAll();
    $products = $pdo->query(<<<'SQL'
        SELECT p.name AS id, p.name, p.fiado_price_usd, p.sale_price_usd, p.category,
               COALESCE(pos.quantity, 0) + COALESCE(pt.quantity, 0) + COALESCE(prt.quantity, 0) - COALESCE(ft.quantity, 0) - COALESCE(wth.quantity, 0) -
                   CASE WHEN LOWER(p.name) = 'leche'
                        THEN COALESCE((SELECT SUM(milk_quantity) FROM productions WHERE LOWER(product_name) = 'queso'), 0)
                        ELSE 0 END AS stock,
               CASE WHEN LOWER(p.name) = 'leche' THEN 'litros' WHEN LOWER(p.name) = 'queso' THEN 'kilos' ELSE 'unidades' END AS stock_unit,
               COALESCE(pht.highest_unit_cost_usd, 0) AS highest_purchase_cost_usd,
               CASE WHEN pos.product_name IS NULL AND pt.product_name IS NULL
                          AND prt.product_name IS NULL AND ft.product_name IS NULL AND wth.product_name IS NULL
                          AND LOWER(p.name) NOT IN ('leche', 'queso')
                    THEN 1 ELSE 0 END AS can_delete
        FROM products p
        LEFT JOIN product_opening_stocks pos ON pos.product_name = p.name
        LEFT JOIN (
            SELECT i.product_name, SUM(i.quantity) AS quantity
            FROM purchase_items i
            GROUP BY i.product_name
        ) pt ON pt.product_name = p.name
        LEFT JOIN (
            SELECT product_name, SUM(quantity) AS quantity
            FROM productions GROUP BY product_name
        ) prt ON prt.product_name = p.name
        LEFT JOIN (
            SELECT i.product_name,
                   MAX((CASE WHEN i.currency = 'BS' THEN i.subtotal / NULLIF(p.exchange_rate, 0) ELSE i.subtotal END) /
                       NULLIF(i.quantity, 0)) AS highest_unit_cost_usd
            FROM purchase_items i JOIN purchases p ON p.id = i.purchase_id
            GROUP BY i.product_name
        ) pht ON pht.product_name = p.name
        LEFT JOIN (
            SELECT product_name, SUM(quantity) AS quantity FROM fiado_items GROUP BY product_name
        ) ft ON ft.product_name = p.name
        LEFT JOIN (
            SELECT product_name, SUM(quantity) AS quantity FROM stock_withdrawals GROUP BY product_name
        ) wth ON wth.product_name = p.name
        ORDER BY p.name
        SQL)->fetchAll();
    $users = $pdo->query('SELECT email FROM users ORDER BY email')->fetchAll();

    $purchases = $pdo->query(<<<'SQL'
        SELECT p.id, p.supplier_rif AS supplier_id, s.name AS supplier_name, p.date AS purchase_date,
               p.time AS purchase_time, p.exchange_rate, p.customer_name, p.vat_usd
        FROM purchases p JOIN suppliers s ON s.rif = p.supplier_rif
        ORDER BY p.date DESC, p.time DESC, p.id DESC
        SQL)->fetchAll();
    $purchaseIndex = [];
    foreach ($purchases as $index => &$purchase) {
        $purchase['items'] = [];
        $purchase['payments'] = [];
        $purchase['net_usd'] = 0.0;
        $purchase['net_bs'] = 0.0;
        $purchase['total_usd'] = 0.0;
        $purchase['paid_usd'] = 0.0;
        $purchase['_has_usd_items'] = false;
        $purchase['_has_bs_items'] = false;
        $purchaseIndex[(string)$purchase['id']] = $index;
    }
    unset($purchase);

    $items = $pdo->query('SELECT i.id, i.purchase_id, i.product_name AS product_id, p.name AS description, p.fiado_price_usd, p.sale_price_usd, i.quantity, i.subtotal, i.currency FROM purchase_items i JOIN products p ON p.name = i.product_name ORDER BY i.id')->fetchAll();
    foreach ($items as $item) {
        $purchaseId = (string)$item['purchase_id'];
        if (!isset($purchaseIndex[$purchaseId])) {
            continue;
        }
        $purchase = &$purchases[$purchaseIndex[$purchaseId]];
        $rate = (float)$purchase['exchange_rate'];
        $subtotal = (float)$item['subtotal'];
        if ($item['currency'] === 'BS') {
            $purchase['_has_bs_items'] = true;
            $purchase['net_bs'] += $subtotal;
            $subtotalUsd = $rate > 0 ? $subtotal / $rate : 0;
        } else {
            $purchase['_has_usd_items'] = true;
            $purchase['net_bs'] += $rate > 0 ? $subtotal * $rate : 0;
            $subtotalUsd = $subtotal;
        }
        $item['unit_cost_usd'] = $item['quantity'] > 0 ? $subtotalUsd / (float)$item['quantity'] : 0;
        $purchase['net_usd'] += $subtotalUsd;
        $purchase['items'][] = $item;
        unset($purchase);
    }
    foreach ($pdo->query('SELECT * FROM purchase_payments ORDER BY paid_at DESC, id DESC')->fetchAll() as $payment) {
        $purchaseId = (string)$payment['purchase_id'];
        if (!isset($purchaseIndex[$purchaseId])) {
            continue;
        }
        $payment['amount_usd'] = $payment['currency'] === 'BS'
            ? (float)$payment['amount'] / (float)$payment['exchange_rate']
            : (float)$payment['amount'];
        $purchases[$purchaseIndex[$purchaseId]]['paid_usd'] += $payment['amount_usd'];
        $purchases[$purchaseIndex[$purchaseId]]['payments'][] = $payment;
    }
    foreach ($purchases as &$purchase) {
        $rate = (float)$purchase['exchange_rate'];
        $purchase['vat_usd'] = (float)$purchase['vat_usd'];
        $purchase['vat_bs'] = $rate > 0 ? round($purchase['vat_usd'] * $rate, 2) : 0.0;
        $purchase['total_usd'] = round($purchase['net_usd'], 2);
        $purchase['total_bs'] = round($purchase['net_bs'], 2);
        if ($rate <= 0 && $purchase['_has_bs_items']) {
            $purchase['net_usd'] = null;
            $purchase['total_usd'] = null;
            $purchase['balance_usd'] = null;
        } else {
            $purchase['net_usd'] = round($purchase['net_usd'] - $purchase['vat_usd'], 2);
            $purchase['balance_usd'] = round($purchase['total_usd'] - $purchase['paid_usd'], 2);
        }
        if ($rate <= 0 && $purchase['_has_usd_items']) {
            $purchase['net_bs'] = null;
            $purchase['total_bs'] = null;
        } else {
            $purchase['net_bs'] = round($purchase['net_bs'] - $purchase['vat_bs'], 2);
        }
        $purchase['paid_usd'] = round($purchase['paid_usd'], 2);
        unset($purchase['_has_usd_items'], $purchase['_has_bs_items']);
    }
    unset($purchase);

    $productions = $pdo->query(<<<'SQL'
        SELECT pr.id, pr.product_name AS product_id, p.name AS product_name, pr.date AS production_date, pr.quantity,
               pr.cost AS cost_amount, pr.currency, pr.exchange_rate, pr.milk_quantity
        FROM productions pr JOIN products p ON p.name = pr.product_name
        ORDER BY pr.date DESC, pr.id DESC
        SQL)->fetchAll();
    foreach ($productions as &$production) {
        $rate = (float)$production['exchange_rate'];
        $production['total_cost_usd'] = $production['currency'] === 'BS'
            ? (float)$production['cost_amount'] / $rate
            : (float)$production['cost_amount'];
        $production['total_cost_bs'] = $production['currency'] === 'BS'
            ? (float)$production['cost_amount']
            : ($rate > 0 ? (float)$production['cost_amount'] * $rate : null);
        $production['unit_cost_usd'] = (float)$production['quantity'] > 0
            ? $production['total_cost_usd'] / (float)$production['quantity']
            : 0.0;
    }
    unset($production);

    $fiados = $pdo->query(<<<'SQL'
        SELECT f.id, f.client_nickname AS client_id, c.nickname AS client_name, f.date AS fiado_date
        FROM fiados f JOIN clients c ON c.nickname = f.client_nickname
        ORDER BY f.date DESC, f.id DESC
        SQL)->fetchAll();
    $fiadoIndex = [];
    foreach ($fiados as $index => &$fiado) {
        $fiado['items'] = [];
        $fiado['payments'] = [];
        $fiado['total_usd'] = 0.0;
        $fiado['paid_usd'] = 0.0;
        $fiadoIndex[(int)$fiado['id']] = $index;
    }
    unset($fiado);
    foreach ($pdo->query('SELECT i.id, i.fiado_id, i.product_name AS product_id, p.name AS description, i.quantity, i.product_fiado_price_usd AS unit_price_usd FROM fiado_items i JOIN products p ON p.name = i.product_name ORDER BY i.id')->fetchAll() as $item) {
        $fiadoId = (int)$item['fiado_id'];
        if (!isset($fiadoIndex[$fiadoId])) {
            continue;
        }
        $item['subtotal_usd'] = (float)$item['quantity'] * (float)$item['unit_price_usd'];
        $fiados[$fiadoIndex[$fiadoId]]['total_usd'] += $item['subtotal_usd'];
        $fiados[$fiadoIndex[$fiadoId]]['items'][] = $item;
    }
    foreach ($pdo->query('SELECT * FROM fiado_payments ORDER BY paid_at DESC, id DESC')->fetchAll() as $payment) {
        $fiadoId = (int)$payment['fiado_id'];
        if (!isset($fiadoIndex[$fiadoId])) {
            continue;
        }
        $payment['amount_usd'] = $payment['currency'] === 'BS'
            ? (float)$payment['amount'] / (float)$payment['exchange_rate']
            : (float)$payment['amount'];
        $fiados[$fiadoIndex[$fiadoId]]['paid_usd'] += $payment['amount_usd'];
        $fiados[$fiadoIndex[$fiadoId]]['payments'][] = $payment;
    }
    foreach ($fiados as &$fiado) {
        $fiado['total_usd'] = round($fiado['total_usd'], 2);
        $fiado['paid_usd'] = round($fiado['paid_usd'], 2);
        $fiado['balance_usd'] = round($fiado['total_usd'] - $fiado['paid_usd'], 2);
    }
    unset($fiado);

    $withdrawals = $pdo->query(<<<'SQL'
        SELECT id, product_name, date AS withdrawal_date, quantity, reason
        FROM stock_withdrawals
        ORDER BY date DESC, id DESC
        SQL)->fetchAll();

    return compact('suppliers', 'clients', 'products', 'users', 'purchases', 'fiados', 'productions', 'withdrawals');
}

function availableProductStock(PDO $pdo, string $productName): float
{
    $stmt = $pdo->prepare(<<<'SQL'
        SELECT COALESCE((SELECT SUM(quantity) FROM purchase_items WHERE product_name = ?), 0) +
               COALESCE((SELECT quantity FROM product_opening_stocks WHERE product_name = ?), 0) +
               COALESCE((SELECT SUM(quantity) FROM productions WHERE product_name = ?), 0) -
               COALESCE((SELECT SUM(quantity) FROM fiado_items WHERE product_name = ?), 0) -
               COALESCE((SELECT SUM(quantity) FROM stock_withdrawals WHERE product_name = ?), 0) -
               CASE WHEN LOWER(?) = 'leche' THEN COALESCE((SELECT SUM(milk_quantity) FROM productions WHERE LOWER(product_name) = 'queso'), 0) ELSE 0 END
        SQL);
    $stmt->execute([$productName, $productName, $productName, $productName, $productName, $productName]);
    return (float)$stmt->fetchColumn();
}

function updateOpenFiadoProductPrices(PDO $pdo, string $productName, float $price): void
{
    $fiados = $pdo->query(<<<'SQL'
        SELECT f.id,
               COALESCE((SELECT SUM(i.quantity * i.product_fiado_price_usd) FROM fiado_items i WHERE i.fiado_id = f.id), 0) AS total_usd,
               COALESCE((SELECT SUM(CASE WHEN p.currency = 'BS' THEN p.amount / NULLIF(p.exchange_rate, 0) ELSE p.amount END)
                         FROM fiado_payments p WHERE p.fiado_id = f.id), 0) AS paid_usd
        FROM fiados f
        SQL)->fetchAll();
    $update = $pdo->prepare('UPDATE fiado_items SET product_fiado_price_usd = ? WHERE fiado_id = ? AND product_name = ?');

    foreach ($fiados as $fiado) {
        $total = round((float)$fiado['total_usd'], 2);
        $paid = round((float)$fiado['paid_usd'], 2);
        if (round($total - $paid, 2) > 0.005) {
            $update->execute([$price, (int)$fiado['id'], $productName]);
        }
    }
}

function updateProductSalePrice(PDO $pdo, string $productName, float $price): void
{
    $current = $pdo->prepare('SELECT sale_price_usd FROM products WHERE name = ?');
    $current->execute([$productName]);
    $currentPrice = $current->fetchColumn();
    if ($currentPrice === false) {
        throw new ApiException('El producto ya no existe.', 404);
    }
    if ((float)$currentPrice === $price) {
        return;
    }

    $pdo->prepare('UPDATE products SET sale_price_usd = ? WHERE name = ?')->execute([$price, $productName]);
}

function updateProductFiadoPrice(PDO $pdo, string $productName, float $price): void
{
    $current = $pdo->prepare('SELECT fiado_price_usd FROM products WHERE name = ?');
    $current->execute([$productName]);
    $currentPrice = $current->fetchColumn();
    if ($currentPrice === false) {
        throw new ApiException('El producto ya no existe.', 404);
    }
    if ((float)$currentPrice === $price) {
        return;
    }

    $pdo->prepare('UPDATE products SET fiado_price_usd = ? WHERE name = ?')->execute([$price, $productName]);
    updateOpenFiadoProductPrices($pdo, $productName, $price);
}

function updateProductPrices(PDO $pdo, string $productName, float $salePrice, float $fiadoPrice): void
{
    updateProductSalePrice($pdo, $productName, $salePrice);
    updateProductFiadoPrice($pdo, $productName, $fiadoPrice);
}

function highestPurchaseUnitCostUsd(PDO $pdo, string $productName): float
{
    $stmt = $pdo->prepare(<<<'SQL'
        SELECT COALESCE(MAX(
            (CASE WHEN i.currency = 'BS' THEN i.subtotal / NULLIF(p.exchange_rate, 0) ELSE i.subtotal END) /
            NULLIF(i.quantity, 0)
        ), 0)
        FROM purchase_items i
        JOIN purchases p ON p.id = i.purchase_id
        WHERE i.product_name = ?
        SQL);
    $stmt->execute([$productName]);
    return (float)$stmt->fetchColumn();
}

function currency(array $data, string $key = 'currency'): string
{
    $value = strtoupper(text($data, $key, 3));
    if (!in_array($value, ['USD', 'BS'], true)) {
        throw new ApiException('Selecciona una moneda válida.');
    }
    return $value;
}

function saveSupplier(PDO $pdo, array $data): string
{
    $originalRif = text($data, 'original_rif', 40, false);
    $name = text($data, 'name');
    $rif = text($data, 'rif', 40);

    if ($originalRif !== '') {
        $current = $pdo->prepare('SELECT rif FROM suppliers WHERE rif = ?');
        $current->execute([$originalRif]);
        if (!$current->fetch()) {
            throw new ApiException('El proveedor ya no existe.', 404);
        }
        $stmt = $pdo->prepare('UPDATE suppliers SET name = ?, rif = ? WHERE rif = ?');
        $stmt->execute([$name, $rif, $originalRif]);
        return $rif;
    }

    $stmt = $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)');
    $stmt->execute([$name, $rif]);
    return $rif;
}

function saveProduct(PDO $pdo, array $data): string
{
    $originalName = text($data, 'original_name', 180, false);
    $name = text($data, 'name', 180);
    $salePrice = numberValue(['sale_price_usd' => decimalInput($data['sale_price_usd'] ?? null)], 'sale_price_usd', 0);
    $fiadoPrice = numberValue(['fiado_price_usd' => decimalInput($data['fiado_price_usd'] ?? null)], 'fiado_price_usd', 0);
    $category = text($data, 'category', 100, false);

    if ($originalName !== '') {
        $exists = $pdo->prepare('SELECT name FROM products WHERE name = ?');
        $exists->execute([$originalName]);
        $current = $exists->fetch();
        if (!$current) {
            throw new ApiException('El producto ya no existe.', 404);
        }
        if (in_array(strtolower($originalName), ['leche', 'queso'], true) && $name !== $originalName) {
            throw new ApiException('Los productos Leche y Queso son permanentes y no se pueden renombrar.');
        }
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare('UPDATE products SET name = ?, category = ? WHERE name = ?');
            $stmt->execute([$name, $category, $originalName]);
            updateProductPrices($pdo, $name, $salePrice, $fiadoPrice);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
        return $name;
    }

    $initialStock = optionalNumberValue(
        ['initial_stock' => decimalInput($data['initial_stock'] ?? null)],
        'initial_stock',
        0
    ) ?? 0;
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('INSERT INTO products(name, fiado_price_usd, sale_price_usd, category) VALUES (?, ?, ?, ?)');
        $stmt->execute([$name, $fiadoPrice, $salePrice, $category]);
        if ($initialStock > 0) {
            $openingStock = $pdo->prepare('INSERT INTO product_opening_stocks(product_name, quantity) VALUES (?, ?)');
            $openingStock->execute([$name, $initialStock]);
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
    return $name;
}

function saveUser(PDO $pdo, array $data): string
{
    $originalEmail = strtolower(trim((string)($data['original_email'] ?? $data['id'] ?? '')));
    $email = strtolower(text($data, 'email', 180));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/@gmail\.com$/i', $email)) {
        throw new ApiException('Ingresa una dirección válida de Gmail.');
    }
    if ($originalEmail !== '') {
        $stmt = $pdo->prepare('UPDATE users SET email = ? WHERE email = ?');
        $stmt->execute([$email, $originalEmail]);
        if ($stmt->rowCount() === 0 && !publicUser($pdo, $originalEmail)) {
            throw new ApiException('El usuario ya no existe.', 404);
        }
        if (strcasecmp((string)($_SESSION['user_email'] ?? ''), $originalEmail) === 0) {
            $_SESSION['user_email'] = $email;
        }
        return $email;
    }
    $stmt = $pdo->prepare('INSERT INTO users(email) VALUES (?)');
    $stmt->execute([$email]);
    return $email;
}

function generatedPurchaseCode(PDO $pdo, int $sequence, string $excludeId): string
{
    $base = str_pad((string)$sequence, 6, '0', STR_PAD_LEFT);
    $candidate = $base;
    $suffix = 1;
    $exists = $pdo->prepare('SELECT 1 FROM purchases WHERE id = ? AND id <> ?');
    do {
        $exists->execute([$candidate, $excludeId]);
        if ($exists->fetchColumn() === false) {
            return $candidate;
        }
        $candidate = $base . '-' . $suffix++;
    } while (true);
}

function savePurchase(PDO $pdo, array $data): string
{
    $originalId = text($data, 'original_id', 60, false);
    $id = text($data, 'id', 60, false);
    $isNew = $originalId === '';
    $supplierRif = text($data, 'supplier_id', 40);
    $date = validDate($data, 'purchase_date');
    $time = text($data, 'purchase_time', 5, false);
    if ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
        throw new ApiException('La hora indicada no es válida.');
    }
    $rate = optionalNumberValue($data, 'exchange_rate', 0.000001) ?? 0;
    $vatBs = optionalNumberValue($data, 'vat_bs', 0) ?? 0;
    if ($vatBs > 0 && $rate <= 0) {
        throw new ApiException('Indica la tasa de compra para convertir el I.V.A. a dólares.');
    }
    $vatUsd = $rate > 0 ? $vatBs / $rate : 0;
    $customer = text($data, 'customer_name', 180, false);
    $items = $data['items'] ?? [];
    if (!is_array($items) || count($items) < 1 || count($items) > 100) {
        throw new ApiException('Agrega al menos un producto a la compra.');
    }
    $supplier = $pdo->prepare('SELECT rif FROM suppliers WHERE rif = ?');
    $supplier->execute([$supplierRif]);
    if (!$supplier->fetch()) {
        throw new ApiException('Selecciona un proveedor válido.');
    }
    $pdo->beginTransaction();
    try {
        $stockBefore = [];
        $previousProductNames = [];
        if (!$isNew) {
            if ($id === '') {
                $id = $originalId;
            }
            $stmt = $pdo->prepare('UPDATE purchases SET id = ?, supplier_rif = ?, date = ?, time = ?, exchange_rate = ?, customer_name = ?, vat_usd = ? WHERE id = ?');
            $stmt->execute([$id, $supplierRif, $date, $time, $rate, $customer, $vatUsd, $originalId]);
            if ($stmt->rowCount() === 0) {
                $exists = $pdo->prepare('SELECT id FROM purchases WHERE id = ?');
                $exists->execute([$originalId]);
                if (!$exists->fetch()) {
                    throw new ApiException('La compra ya no existe.', 404);
                }
            }
            $oldItems = $pdo->prepare('SELECT product_name FROM purchase_items WHERE purchase_id = ?');
            $oldItems->execute([$id]);
            $previousProductNames = array_map('strval', $oldItems->fetchAll(PDO::FETCH_COLUMN));
            foreach ($previousProductNames as $productName) {
                $stockBefore[(string)$productName] = availableProductStock($pdo, (string)$productName);
            }
            $pdo->prepare('DELETE FROM purchase_items WHERE purchase_id = ?')->execute([$id]);
        } else {
            $needsGeneratedId = $id === '';
            $temporaryId = $needsGeneratedId ? 'PENDING-' . bin2hex(random_bytes(16)) : $id;
            $stmt = $pdo->prepare('INSERT INTO purchases(id, supplier_rif, date, time, exchange_rate, customer_name, vat_usd) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$temporaryId, $supplierRif, $date, $time, $rate, $customer, $vatUsd]);
            $sequence = (int)$pdo->query('SELECT COUNT(*) FROM purchases')->fetchColumn();
            $id = $temporaryId;
            if ($needsGeneratedId) {
                $id = generatedPurchaseCode($pdo, $sequence, $temporaryId);
                $pdo->prepare('UPDATE purchases SET id = ? WHERE id = ?')->execute([$id, $temporaryId]);
            }
        }
        $productLookup = $pdo->prepare('SELECT name FROM products WHERE name = ?');
        $productInsert = $pdo->prepare('INSERT INTO products(name, fiado_price_usd, sale_price_usd) VALUES (?, ?, ?)');
        $insert = $pdo->prepare('INSERT INTO purchase_items(purchase_id, product_name, quantity, subtotal, currency) VALUES (?, ?, ?, ?, ?)');
        $itemsTotalBs = 0.0;
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new ApiException('Hay un producto de compra inválido.');
            }
            $description = text($item, 'description', 180);
            $salePrice = numberValue(['sale_price_usd' => decimalInput($item['sale_price_usd'] ?? null)], 'sale_price_usd', 0);
            $fiadoPrice = numberValue(['fiado_price_usd' => decimalInput($item['fiado_price_usd'] ?? null)], 'fiado_price_usd', 0);
            $productLookup->execute([$description]);
            $productName = $productLookup->fetchColumn();
            if ($productName === false) {
                $productInsert->execute([$description, $fiadoPrice, $salePrice]);
                $productName = $description;
            } else {
                $productName = (string)$productName;
                updateProductPrices($pdo, $productName, $salePrice, $fiadoPrice);
            }
            if (!array_key_exists($productName, $stockBefore)) {
                $stockBefore[$productName] = availableProductStock($pdo, $productName);
            }
            $itemCurrency = currency($item);
            $subtotal = numberValue($item, 'subtotal', 0);
            if ($itemCurrency === 'BS' && $rate <= 0) {
                throw new ApiException('Indica la tasa de compra para convertir subtotales en bolívares.');
            }
            $itemsTotalBs += $itemCurrency === 'BS' ? $subtotal : $subtotal * $rate;
            $insert->execute([
                $id,
                $productName,
                numberValue($item, 'quantity', 0.000001),
                $subtotal,
                $itemCurrency,
            ]);
        }
        if ($vatBs > $itemsTotalBs + 0.005) {
            throw new ApiException('El I.V.A. no puede superar el total estimado de la compra.');
        }
        foreach ($stockBefore as $productName => $previousStock) {
            $productName = (string)$productName;
            $available = availableProductStock($pdo, $productName);
            if ($available < -0.0000001 && $available < $previousStock - 0.0000001) {
                throw new ApiException('No puedes reducir la compra: ya hay unidades fiadas de ' . $productName . '.');
            }
        }
        $deleteOrphanedProduct = $pdo->prepare(<<<'SQL'
            DELETE FROM products
            WHERE name = ?
              AND NOT EXISTS (SELECT 1 FROM product_opening_stocks WHERE product_name = ?)
              AND NOT EXISTS (SELECT 1 FROM purchase_items WHERE product_name = ?)
              AND NOT EXISTS (SELECT 1 FROM productions WHERE product_name = ?)
              AND NOT EXISTS (SELECT 1 FROM fiado_items WHERE product_name = ?)
            SQL);
        foreach (array_unique($previousProductNames) as $productName) {
            $deleteOrphanedProduct->execute([$productName, $productName, $productName, $productName, $productName]);
        }
        if ($isNew && trim((string)($data['initial_payment_amount'] ?? '')) !== '') {
            savePayment($pdo, 'purchase', [
                'purchase_id' => $id,
                'amount' => $data['initial_payment_amount'],
                'currency' => $data['initial_payment_currency'] ?? '',
                'exchange_rate' => $rate > 0 ? $rate : '',
            ]);
        }
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function saveFiado(PDO $pdo, array $data): int
{
    $id = (int)($data['id'] ?? 0);
    $clientNickname = text($data, 'client_id', 80);
    $date = validDate($data, 'fiado_date');
    $items = $data['items'] ?? [];
    if (!is_array($items) || count($items) < 1 || count($items) > 100) {
        throw new ApiException('Agrega al menos un producto al fiao.');
    }
    $client = $pdo->prepare('SELECT nickname FROM clients WHERE nickname = ?');
    $client->execute([$clientNickname]);
    if (!$client->fetch()) {
        throw new ApiException('Selecciona un cliente válido.');
    }
    $normalizedItems = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            throw new ApiException('Hay un producto fiado inválido.');
        }
        $productName = trim((string)($item['product_id'] ?? ''));
        if ($productName === '') {
            throw new ApiException('Selecciona un producto del catálogo para el fiao.');
        }
        $unitPrice = optionalNumberValue(
            ['unit_price_usd' => decimalInput($item['unit_price_usd'] ?? null)],
            'unit_price_usd',
            0.000001
        );
        $normalizedItems[] = [
            'product_id' => $productName,
            'quantity' => numberValue($item, 'quantity', 0.000001),
            'unit_price_usd' => $unitPrice,
        ];
    }

    $pdo->beginTransaction();
    try {
        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE fiados SET client_nickname = ?, date = ? WHERE id = ?');
            $stmt->execute([$clientNickname, $date, $id]);
            if ($stmt->rowCount() === 0) {
                $exists = $pdo->prepare('SELECT id FROM fiados WHERE id = ?');
                $exists->execute([$id]);
                if (!$exists->fetch()) {
                    throw new ApiException('El fiao ya no existe.', 404);
                }
            }
            $pdo->prepare('DELETE FROM fiado_items WHERE fiado_id = ?')->execute([$id]);
        } else {
            $stmt = $pdo->prepare('INSERT INTO fiados(client_nickname, date) VALUES (?, ?)');
            $stmt->execute([$clientNickname, $date]);
            $id = (int)$pdo->lastInsertId();
        }

        $insert = $pdo->prepare('INSERT INTO fiado_items(fiado_id, product_name, quantity, product_fiado_price_usd) VALUES (?, ?, ?, ?)');
        $product = $pdo->prepare('SELECT name, fiado_price_usd FROM products WHERE name = ?');
        foreach ($normalizedItems as $item) {
            $product->execute([$item['product_id']]);
            $productRecord = $product->fetch();
            if (!$productRecord) {
                throw new ApiException('Uno de los productos seleccionados ya no existe.');
            }
            $productName = (string)$productRecord['name'];
            if (availableProductStock($pdo, $item['product_id']) + 0.0000001 < $item['quantity']) {
                throw new ApiException('No hay existencias suficientes de ' . $productName . '.');
            }
            $unitPrice = $item['unit_price_usd'] ?? (float)$productRecord['fiado_price_usd'];
            if ($unitPrice <= 0) {
                throw new ApiException('Indica un precio de fiado para ' . $productName . ' o actualízalo en Productos.');
            }
            $insert->execute([$id, $productName, $item['quantity'], $unitPrice]);
        }
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function saveProduction(PDO $pdo, array $data): int
{
    $id = (int)($data['id'] ?? 0);
    $date = validDate($data, 'production_date');
    $quantity = numberValue(['quantity' => decimalInput($data['quantity'] ?? null)], 'quantity', 0.000001);
    $milkQuantity = numberValue(['milk_quantity' => decimalInput($data['milk_quantity'] ?? null)], 'milk_quantity', 0.000001);
    $salePrice = optionalNumberValue(
        ['sale_price_usd' => decimalInput($data['sale_price_usd'] ?? null)],
        'sale_price_usd',
        0
    );
    $fiadoPrice = optionalNumberValue(
        ['fiado_price_usd' => decimalInput($data['fiado_price_usd'] ?? null)],
        'fiado_price_usd',
        0
    );
    $requestedProductName = trim((string)($data['product_name'] ?? ''));
    if (strcasecmp($requestedProductName, 'Queso') !== 0) {
        throw new ApiException('Las producciones solo se registran para Queso.');
    }
    $productName = 'Queso';

    $pdo->beginTransaction();
    try {
        $previousProductName = '';
        if ($id > 0) {
            $current = $pdo->prepare('SELECT product_name FROM productions WHERE id = ?');
            $current->execute([$id]);
            $previousProductName = (string)$current->fetchColumn();
            if ($previousProductName === '') {
                throw new ApiException('La producción ya no existe.', 404);
            }
            if (strcasecmp($previousProductName, 'Queso') !== 0) {
                throw new ApiException('Las producciones antiguas de otros productos no se pueden editar; puedes conservarlas o eliminarlas.');
            }
        }

        $milk = $pdo->prepare('SELECT name FROM products WHERE name = ?');
        $milk->execute(['Leche']);
        if ($milk->fetchColumn() === false) {
            throw new ApiException('No se encontró el producto preinstalado Leche.');
        }
        $cheese = $pdo->prepare('SELECT name FROM products WHERE name = ?');
        $cheese->execute([$productName]);
        if ($cheese->fetchColumn() === false) {
            throw new ApiException('No se encontró el producto preinstalado Queso.');
        }
        if ($salePrice !== null) {
            updateProductSalePrice($pdo, $productName, $salePrice);
        }
        if ($fiadoPrice !== null) {
            updateProductFiadoPrice($pdo, $productName, $fiadoPrice);
        }
        $cost = $milkQuantity * highestPurchaseUnitCostUsd($pdo, 'Leche');

        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE productions SET product_name = ?, date = ?, quantity = ?, cost = ?, currency = ?, exchange_rate = ?, milk_quantity = ? WHERE id = ?');
            $stmt->execute([$productName, $date, $quantity, $cost, 'USD', 0, $milkQuantity, $id]);
        } else {
            $stmt = $pdo->prepare('INSERT INTO productions(product_name, date, quantity, cost, currency, exchange_rate, milk_quantity) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$productName, $date, $quantity, $cost, 'USD', 0, $milkQuantity]);
            $id = (int)$pdo->lastInsertId();
        }

        foreach (array_unique(array_filter([$previousProductName, $productName, 'Leche'])) as $stockProductName) {
            if (availableProductStock($pdo, $stockProductName) < -0.0000001) {
                throw new ApiException($stockProductName === 'Leche'
                    ? 'No puedes registrar o reducir esta producción: no hay suficientes litros de Leche disponibles.'
                    : 'No puedes reducir esta producción: ya hay unidades fiadas de ' . $stockProductName . '.');
            }
        }

        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function saveWithdrawal(PDO $pdo, array $data): int
{
    $id = (int)($data['id'] ?? 0);
    $productName = text($data, 'product_name', 180);
    $date = validDate($data, 'withdrawal_date');
    $quantity = numberValue(['quantity' => decimalInput($data['quantity'] ?? null)], 'quantity', 0.000001);
    $reason = text($data, 'reason', 16);
    if (!in_array($reason, ['personal', 'gift'], true)) {
        throw new ApiException('Selecciona si el retiro es por consumo o para regalar.');
    }

    $pdo->beginTransaction();
    try {
        $product = $pdo->prepare('SELECT name FROM products WHERE name = ?');
        $product->execute([$productName]);
        $canonicalProductName = $product->fetchColumn();
        if ($canonicalProductName === false) {
            throw new ApiException('Selecciona un producto válido del inventario.');
        }

        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE stock_withdrawals SET product_name = ?, date = ?, quantity = ?, reason = ? WHERE id = ?');
            $stmt->execute([$canonicalProductName, $date, $quantity, $reason, $id]);
            if ($stmt->rowCount() === 0) {
                $exists = $pdo->prepare('SELECT id FROM stock_withdrawals WHERE id = ?');
                $exists->execute([$id]);
                if (!$exists->fetch()) {
                    throw new ApiException('El retiro ya no existe.', 404);
                }
            }
        } else {
            $stmt = $pdo->prepare('INSERT INTO stock_withdrawals(product_name, date, quantity, reason) VALUES (?, ?, ?, ?)');
            $stmt->execute([$canonicalProductName, $date, $quantity, $reason]);
            $id = (int)$pdo->lastInsertId();
        }

        if (availableProductStock($pdo, (string)$canonicalProductName) < -0.0000001) {
            throw new ApiException('No puedes retirar más unidades de ' . $canonicalProductName . ' de las que hay disponibles.');
        }
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function savePayment(PDO $pdo, string $entity, array $data): int
{
    if (!in_array($entity, ['purchase', 'fiado'], true)) {
        throw new ApiException('El tipo de pago no es válido.');
    }
    $parentId = $entity === 'purchase'
        ? trim((string)($data['purchase_id'] ?? ''))
        : (int)($data['fiado_id'] ?? 0);
    if ($parentId === '' || $parentId === 0) {
        throw new ApiException('Selecciona un registro válido para asociar el pago.');
    }
    $amount = numberValue($data, 'amount', 0.000001);
    $currency = currency($data);
    $rate = optionalNumberValue($data, 'exchange_rate', 0.000001);
    if ($rate === null) {
        if ($currency === 'BS') {
            throw new ApiException('Indica la tasa del pago para convertir bolívares a dólares.');
        }
        $rate = 1;
    }
    $parentTable = $entity === 'purchase' ? 'purchases' : 'fiados';
    $paymentTable = $entity === 'purchase' ? 'purchase_payments' : 'fiado_payments';
    $exists = $pdo->prepare("SELECT id FROM {$parentTable} WHERE id = ?");
    $exists->execute([$parentId]);
    if (!$exists->fetch()) {
        throw new ApiException('El registro asociado ya no existe.', 404);
    }
    $stmt = $pdo->prepare("INSERT INTO {$paymentTable}({$entity}_id, amount, currency, exchange_rate) VALUES (?, ?, ?, ?)");
    $stmt->execute([$parentId, $amount, $currency, $rate]);
    return (int)$pdo->lastInsertId();
}

function saveEntity(PDO $pdo, string $entity, array $data): int|string
{
    switch ($entity) {
        case 'brand':
            return saveBrandName($pdo, $data);
        case 'supplier':
            return saveSupplier($pdo, $data);
        case 'product':
            return saveProduct($pdo, $data);
        case 'user':
            return saveUser($pdo, $data);
        case 'purchase':
            return savePurchase($pdo, $data);
        case 'fiado':
            return saveFiado($pdo, $data);
        case 'production':
            return saveProduction($pdo, $data);
        case 'withdrawal':
            return saveWithdrawal($pdo, $data);
        case 'client':
            $originalNickname = text($data, 'original_nickname', 80, false);
            $nickname = text($data, 'nickname', 80);
            if ($originalNickname !== '') {
                $stmt = $pdo->prepare('UPDATE clients SET nickname = ? WHERE nickname = ?');
                $stmt->execute([$nickname, $originalNickname]);
                if ($stmt->rowCount() === 0) {
                    $exists = $pdo->prepare('SELECT nickname FROM clients WHERE nickname = ?');
                    $exists->execute([$originalNickname]);
                    if (!$exists->fetch()) {
                        throw new ApiException('El cliente ya no existe.', 404);
                    }
                }
                return $nickname;
            }
            $stmt = $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)');
            $stmt->execute([$nickname]);
            return $nickname;
        default:
            throw new ApiException('El tipo de registro solicitado no es válido.', 404);
    }
}

function deleteEntity(PDO $pdo, string $entity, int|string $id): void
{
    if ($entity === 'user') {
        $email = strtolower(trim((string)$id));
        if ($email === '') {
            throw new ApiException('El registro seleccionado no es válido.');
        }
        if (hash_equals(strtolower((string)($_SESSION['user_email'] ?? '')), $email)) {
            throw new ApiException('No puedes eliminar el usuario con el que tienes la sesión abierta.');
        }
        if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() <= 1) {
            throw new ApiException('Debe existir al menos un usuario administrador.');
        }
        $stmt = $pdo->prepare('DELETE FROM users WHERE email = ?');
        $stmt->execute([$email]);
        if ($stmt->rowCount() === 0) {
            throw new ApiException('El registro ya no existe.', 404);
        }
        return;
    }

    if (in_array($entity, ['supplier', 'client', 'product', 'purchase'], true)) {
        $id = trim((string)$id);
        if ($id === '') {
            throw new ApiException('El registro seleccionado no es válido.');
        }
    } else {
        $id = (int)$id;
        if ($id < 1) {
            throw new ApiException('El registro seleccionado no es válido.');
        }
    }
    if ($entity === 'supplier') {
        $table = 'suppliers';
    } elseif ($entity === 'client') {
        $table = 'clients';
    } elseif ($entity === 'product') {
        if (in_array(strtolower((string)$id), ['leche', 'queso'], true)) {
            throw new ApiException('Los productos Leche y Queso son permanentes y no se pueden eliminar.', 409);
        }
        $usage = $pdo->prepare('SELECT 1 FROM product_opening_stocks WHERE product_name = ? UNION ALL SELECT 1 FROM purchase_items WHERE product_name = ? UNION ALL SELECT 1 FROM productions WHERE product_name = ? UNION ALL SELECT 1 FROM fiado_items WHERE product_name = ? UNION ALL SELECT 1 FROM stock_withdrawals WHERE product_name = ? LIMIT 1');
        $usage->execute([$id, $id, $id, $id, $id]);
        if ($usage->fetchColumn() !== false) {
            throw new ApiException('No puedes eliminar un producto con existencias iniciales o registrado en compras, producción, fiados o retiros.', 409);
        }
        $table = 'products';
    } elseif ($entity === 'production') {
        $pdo->beginTransaction();
        try {
            $item = $pdo->prepare('SELECT product_name FROM productions WHERE id = ?');
            $item->execute([$id]);
            $productName = (string)$item->fetchColumn();
            if ($productName === '') {
                throw new ApiException('La producción ya no existe.', 404);
            }
            $stmt = $pdo->prepare('DELETE FROM productions WHERE id = ?');
            $stmt->execute([$id]);
            if (availableProductStock($pdo, $productName) < -0.0000001) {
                throw new ApiException('No puedes eliminar esta producción: hay unidades fiadas de uno de sus productos.');
            }
            $pdo->commit();
            return;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    } elseif ($entity === 'withdrawal') {
        $table = 'stock_withdrawals';
    } elseif ($entity === 'purchase') {
        $pdo->beginTransaction();
        try {
            $items = $pdo->prepare('SELECT product_name FROM purchase_items WHERE purchase_id = ?');
            $items->execute([$id]);
            $productNames = array_map('strval', $items->fetchAll(PDO::FETCH_COLUMN));
            $stmt = $pdo->prepare('DELETE FROM purchases WHERE id = ?');
            $stmt->execute([$id]);
            if ($stmt->rowCount() === 0) {
                throw new ApiException('El registro ya no existe.', 404);
            }
            foreach (array_unique($productNames) as $productName) {
                if (availableProductStock($pdo, $productName) < -0.0000001) {
                    throw new ApiException('No puedes eliminar esta compra: hay unidades fiadas de uno de sus productos.');
                }
            }
            $pdo->commit();
            return;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    } elseif ($entity === 'fiado') {
        $table = 'fiados';
    } else {
        throw new ApiException('El tipo de registro solicitado no es válido.', 404);
    }
    $key = match ($entity) {
        'supplier' => 'rif',
        'client' => 'nickname',
        'product' => 'name',
        default => 'id',
    };
    $stmt = $pdo->prepare("DELETE FROM {$table} WHERE {$key} = ?");
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) {
        throw new ApiException('El registro ya no existe.', 404);
    }
}

try {
    $pdo = db();
    $action = (string)($_GET['action'] ?? 'data');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($action === 'status' && $method === 'GET') {
        $userCount = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $user = !empty($_SESSION['user_email']) ? publicUser($pdo, (string)$_SESSION['user_email'], $_SESSION['google_profile'] ?? []) : null;
        if (!$user) {
            unset($_SESSION['user_id'], $_SESSION['user_email'], $_SESSION['google_profile']);
        }
        $googleNonce = !$user && googleClientId() !== ''
            ? ($_SESSION['google_nonce'] ??= bin2hex(random_bytes(32)))
            : null;
        respond([
            'setup_required' => $userCount === 0,
            'authenticated' => $user !== null,
            'user' => $user,
            'brand_name' => getBrandName($pdo),
            'csrf' => $user ? makeCsrf() : null,
            'google_client_id' => googleClientId(),
            'google_nonce' => $googleNonce,
        ]);
    }

    if ($action === 'google_login' && $method === 'POST') {
        $data = input();
        $identity = verifyGoogleCredential((string)($data['credential'] ?? ''), (string)($_SESSION['google_nonce'] ?? ''));
        $userEmail = resolveGoogleUser($pdo, $identity);
        session_regenerate_id(true);
        unset($_SESSION['google_nonce']);
        unset($_SESSION['user_id']);
        $_SESSION['user_email'] = $userEmail;
        $_SESSION['google_profile'] = ['name' => $identity['name'], 'avatar_url' => $identity['avatar_url']];
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        respond(['ok' => true, 'csrf' => $_SESSION['csrf'], 'user' => publicUser($pdo, $userEmail, $_SESSION['google_profile'])]);
    }

    if ($action === 'logout' && $method === 'POST') {
        requireAuth();
        verifyCsrf();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        respond(['ok' => true]);
    }

    requireAuth();
    if ($action === 'data' && $method === 'GET') {
        respond(['data' => dashboardData($pdo), 'user' => publicUser($pdo, (string)$_SESSION['user_email'], $_SESSION['google_profile'] ?? []), 'brand_name' => getBrandName($pdo), 'csrf' => makeCsrf()]);
    }

    if ($method !== 'POST') {
        throw new ApiException('La acción solicitada no existe.', 404);
    }
    verifyCsrf();
    $data = input();
    if ($action === 'save') {
        $entity = (string)($_GET['entity'] ?? '');
        $id = saveEntity($pdo, $entity, $data);
        respond(['ok' => true, 'id' => $id], 201);
    }
    if ($action === 'payment') {
        $id = savePayment($pdo, (string)($_GET['entity'] ?? ''), $data);
        respond(['ok' => true, 'id' => $id], 201);
    }
    if ($action === 'delete') {
        deleteEntity($pdo, (string)($_GET['entity'] ?? ''), $data['id'] ?? 0);
        respond(['ok' => true]);
    }
    if ($action === 'delete_payment') {
        $entity = (string)($_GET['entity'] ?? '');
        if (!in_array($entity, ['purchase', 'fiado'], true)) {
            throw new ApiException('El tipo de pago no es válido.');
        }
        $table = $entity === 'purchase' ? 'purchase_payments' : 'fiado_payments';
        $stmt = $pdo->prepare("DELETE FROM {$table} WHERE id = ?");
        $stmt->execute([(int)($data['id'] ?? 0)]);
        if ($stmt->rowCount() === 0) {
            throw new ApiException('El pago ya no existe.', 404);
        }
        respond(['ok' => true]);
    }

    throw new ApiException('La acción solicitada no existe.', 404);
} catch (ApiException $error) {
    respond(['error' => $error->getMessage()], $error->status);
} catch (PDOException $error) {
    $driverCode = (int)($error->errorInfo[1] ?? 0);
    $message = str_contains($error->getMessage(), 'UNIQUE constraint failed') || $driverCode === 1062
        ? 'Ya existe un registro con ese nombre, correo o identificador.'
        : (str_contains($error->getMessage(), 'FOREIGN KEY constraint failed') || in_array($driverCode, [1451, 1452], true)
            ? 'No se puede eliminar porque este registro está relacionado con otros datos.'
            : 'No se pudo guardar la información. Verifica los datos e inténtalo de nuevo.');
    error_log('Bodega database error: ' . $error->getMessage());
    respond(['error' => $message], 422);
} catch (Throwable $error) {
    error_log('Bodega API error: ' . $error->getMessage());
    respond(['error' => 'Ocurrió un error inesperado. Inténtalo de nuevo.'], 500);
}