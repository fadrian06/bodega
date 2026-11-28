<?php
declare(strict_types=1);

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

function db(): PDO
{
    static $pdo;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $databasePath = getenv('BODEGA_DB_PATH') ?: __DIR__ . '/storage/bodega.sqlite';
    $pdo = new PDO('sqlite:' . $databasePath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    if (tableExists($pdo, 'businesses') && !tableExists($pdo, 'suppliers')) {
        $pdo->exec('ALTER TABLE businesses RENAME TO suppliers');
    }
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS users (
            email TEXT PRIMARY KEY COLLATE NOCASE NOT NULL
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
            price_usd REAL NOT NULL DEFAULT 0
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
            product_price_usd REAL NOT NULL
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
            exchange_rate REAL NOT NULL DEFAULT 0
        );
        SQL);
    migrateGoogleUsers($pdo);
    migrateClientsCreatedAt($pdo);
    migrateSuppliersCreatedAt($pdo);
    migrateProductsSchema($pdo);
    migrateProductItemTables($pdo);
    migratePurchasesSchema($pdo);
    migrateGeneratedPurchaseCodes($pdo);
    migratePurchaseVatColumn($pdo);
    migrateSupplierLogos($pdo);
    migrateNaturalPrimaryKeys($pdo);
    migrateRenamedColumns($pdo);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_purchases_date ON purchases(date)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_fiados_date ON fiados(date)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_productions_date ON productions(date)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_productions_product ON productions(product_name)');

    return $pdo;
}

function tableExists(PDO $pdo, string $table): bool
{
    $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
    $stmt->execute([$table]);
    return (bool)$stmt->fetchColumn();
}

function tableColumns(PDO $pdo, string $table): array
{
    $columns = [];
    foreach ($pdo->query("PRAGMA table_info({$table})")->fetchAll() as $column) {
        $columns[$column['name']] = $column;
    }
    return $columns;
}

function migrateGoogleUsers(PDO $pdo): void
{
    $columns = tableColumns($pdo, 'users');
    if (($columns['email']['type'] ?? '') === 'TEXT' && (int)($columns['email']['pk'] ?? 0) === 1
        && !isset($columns['id']) && !isset($columns['name']) && !isset($columns['google_sub']) && !isset($columns['avatar_url']) && !isset($columns['password_hash'])
        && !isset($columns['created_at'])) {
        return;
    }

    $rows = $pdo->query('SELECT email FROM users')->fetchAll();
    $pdo->beginTransaction();
    try {
        $pdo->exec('CREATE TABLE users_email_new (email TEXT PRIMARY KEY COLLATE NOCASE NOT NULL)');
        $insert = $pdo->prepare('INSERT INTO users_email_new(email) VALUES (?)');
        foreach ($rows as $row) {
            $email = strtolower(trim((string)$row['email']));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('No se pudo migrar un usuario sin un correo válido.');
            }
            $insert->execute([$email]);
        }
        $pdo->exec('DROP TABLE users');
        $pdo->exec('ALTER TABLE users_email_new RENAME TO users');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function migrateClientsCreatedAt(PDO $pdo): void
{
    $columns = tableColumns($pdo, 'clients');
    if (!isset($columns['created_at'])) {
        return;
    }

    if (version_compare((string)$pdo->query('SELECT sqlite_version()')->fetchColumn(), '3.35.0', '>=')) {
        $pdo->exec('ALTER TABLE clients DROP COLUMN created_at');
        return;
    }

    $foreignKeysEnabled = (int)$pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1;
    if ($foreignKeysEnabled) {
        $pdo->exec('PRAGMA foreign_keys = OFF');
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec(<<<'SQL'
            CREATE TABLE clients_without_created_at (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                nickname TEXT NOT NULL UNIQUE COLLATE NOCASE
            )
            SQL);
        $pdo->exec('INSERT INTO clients_without_created_at(id, nickname) SELECT id, nickname FROM clients');
        $pdo->exec('DROP TABLE clients');
        $pdo->exec('ALTER TABLE clients_without_created_at RENAME TO clients');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    } finally {
        if ($foreignKeysEnabled) {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }
}

function migrateSuppliersCreatedAt(PDO $pdo): void
{
    $columns = tableColumns($pdo, 'suppliers');
    if (!isset($columns['created_at'])) {
        return;
    }

    if (version_compare((string)$pdo->query('SELECT sqlite_version()')->fetchColumn(), '3.35.0', '>=')) {
        $pdo->exec('ALTER TABLE suppliers DROP COLUMN created_at');
        return;
    }

    $foreignKeysEnabled = (int)$pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1;
    if ($foreignKeysEnabled) {
        $pdo->exec('PRAGMA foreign_keys = OFF');
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec(<<<'SQL'
            CREATE TABLE suppliers_without_created_at (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                rif TEXT NOT NULL
            )
            SQL);
        $pdo->exec('INSERT INTO suppliers_without_created_at(id, name, rif) SELECT id, name, rif FROM suppliers');
        $pdo->exec('DROP TABLE suppliers');
        $pdo->exec('ALTER TABLE suppliers_without_created_at RENAME TO suppliers');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    } finally {
        if ($foreignKeysEnabled) {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }
}

function migrateProductsSchema(PDO $pdo): void
{
    $columns = tableColumns($pdo, 'products');
    $legacyColumns = array_values(array_intersect(['stock', 'created_at'], array_keys($columns)));
    if (!$legacyColumns) {
        return;
    }

    if (version_compare((string)$pdo->query('SELECT sqlite_version()')->fetchColumn(), '3.35.0', '>=')) {
        foreach ($legacyColumns as $column) {
            $pdo->exec("ALTER TABLE products DROP COLUMN {$column}");
        }
        return;
    }

    $foreignKeysEnabled = (int)$pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1;
    if ($foreignKeysEnabled) {
        $pdo->exec('PRAGMA foreign_keys = OFF');
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec(<<<'SQL'
            CREATE TABLE products_without_legacy_columns (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL UNIQUE COLLATE NOCASE,
                price_usd REAL NOT NULL DEFAULT 0
            )
            SQL);
        $pdo->exec('INSERT INTO products_without_legacy_columns(id, name, price_usd) SELECT id, name, price_usd FROM products');
        $pdo->exec('DROP TABLE products');
        $pdo->exec('ALTER TABLE products_without_legacy_columns RENAME TO products');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    } finally {
        if ($foreignKeysEnabled) {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }
}

function migrateSupplierLogos(PDO $pdo): void
{
    $columns = tableColumns($pdo, 'suppliers');
    $logoColumns = array_values(array_intersect(['logo_mime', 'logo_data'], array_keys($columns)));
    if (!$logoColumns) {
        return;
    }

    $pdo->exec('UPDATE suppliers SET ' . implode(' = NULL, ', $logoColumns) . ' = NULL');
    if (version_compare((string)$pdo->query('SELECT sqlite_version()')->fetchColumn(), '3.35.0', '>=')) {
        foreach ($logoColumns as $column) {
            $pdo->exec("ALTER TABLE suppliers DROP COLUMN {$column}");
        }
    }
}

function migrateNaturalPrimaryKeys(PDO $pdo): void
{
    $schemas = [
        'suppliers' => ['rif', ['purchases' => [['supplier_id', 'purchases_supplier_rif', 'supplier_rif'], 'rif']]],
        'clients' => ['nickname', ['fiados' => [['client_id', 'client_nickname'], 'nickname']]],
        'products' => ['name', [
            'purchase_items' => [['product_id', 'product_name'], 'name'],
            'fiado_items' => [['product_id', 'product_name'], 'name'],
            'productions' => [['product_id', 'product_name'], 'name'],
        ]],
    ];
    $alreadyMigrated = true;
    foreach ($schemas as $table => [$key, $references]) {
        $columns = tableColumns($pdo, $table);
        if (isset($columns['id']) || ($columns[$key]['type'] ?? '') !== 'TEXT' || (int)($columns[$key]['pk'] ?? 0) !== 1) {
            $alreadyMigrated = false;
        }
        foreach ($references as $referenceTable => [$referenceNames, $target]) {
            $referenceColumns = tableColumns($pdo, $referenceTable);
            $hasTextReference = false;
            foreach ((array)$referenceNames as $referenceName) {
                if (($referenceColumns[$referenceName]['type'] ?? '') === 'TEXT') {
                    $hasTextReference = true;
                    break;
                }
            }
            if (!$hasTextReference || $target !== $key) {
                $alreadyMigrated = false;
            }
        }
    }
    if ($alreadyMigrated) {
        return;
    }

    foreach ([
        'suppliers' => ['rif', 'RIF de proveedor'],
        'clients' => ['nickname', 'apodo de cliente'],
        'products' => ['name', 'nombre de producto'],
    ] as $table => [$column, $label]) {
        $duplicate = $pdo->query("SELECT 1 FROM {$table} GROUP BY {$column} COLLATE NOCASE HAVING COUNT(*) > 1 LIMIT 1")->fetchColumn();
        if ($duplicate !== false) {
            throw new ApiException("No se puede migrar: hay valores duplicados para {$label}. Deben ser únicos antes de volver a cargar la bodega.", 503);
        }
        $empty = $pdo->query("SELECT 1 FROM {$table} WHERE {$column} IS NULL OR TRIM({$column}) = '' LIMIT 1")->fetchColumn();
        if ($empty !== false) {
            throw new ApiException("No se puede migrar: hay registros con {$label} vacío.", 503);
        }
    }
    if ($pdo->query('PRAGMA foreign_key_check')->fetchAll()) {
        throw new ApiException('No se puede migrar porque existen referencias inválidas en la base de datos.', 503);
    }

    $foreignKeysEnabled = (int)$pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1;
    if ($foreignKeysEnabled) {
        $pdo->exec('PRAGMA foreign_keys = OFF');
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec(<<<'SQL'
            CREATE TABLE suppliers_natural (
                rif TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
                name TEXT NOT NULL
            );
            INSERT INTO suppliers_natural(rif, name) SELECT rif, name FROM suppliers;
            CREATE TABLE clients_natural (
                nickname TEXT PRIMARY KEY COLLATE NOCASE NOT NULL
            );
            INSERT INTO clients_natural(nickname) SELECT nickname FROM clients;
            CREATE TABLE products_natural (
                name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
                price_usd REAL NOT NULL DEFAULT 0
            );
            INSERT INTO products_natural(name, price_usd) SELECT name, price_usd FROM products;

            CREATE TABLE purchases_natural (
                id TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
                supplier_id TEXT NOT NULL REFERENCES suppliers_natural(rif) ON UPDATE CASCADE ON DELETE RESTRICT,
                purchase_date TEXT NOT NULL,
                purchase_time TEXT NOT NULL,
                exchange_rate REAL NOT NULL,
                customer_name TEXT NOT NULL,
                vat_usd REAL NOT NULL DEFAULT 0
            );
            INSERT INTO purchases_natural(id, supplier_id, purchase_date, purchase_time, exchange_rate, customer_name, vat_usd)
            SELECT p.id, s.rif, p.purchase_date, p.purchase_time, p.exchange_rate, p.customer_name, p.vat_usd
            FROM purchases p JOIN suppliers s ON s.id = p.supplier_id;

            CREATE TABLE purchase_items_natural (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                purchase_id TEXT NOT NULL REFERENCES purchases_natural(id) ON UPDATE CASCADE ON DELETE CASCADE,
                product_id TEXT NOT NULL REFERENCES products_natural(name) ON UPDATE CASCADE ON DELETE RESTRICT,
                quantity REAL NOT NULL,
                subtotal REAL NOT NULL,
                currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS'))
            );
            INSERT INTO purchase_items_natural(id, purchase_id, product_id, quantity, subtotal, currency)
            SELECT i.id, i.purchase_id, p.name, i.quantity, i.subtotal, i.currency
            FROM purchase_items i JOIN products p ON p.id = i.product_id;

            CREATE TABLE purchase_payments_natural (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                purchase_id TEXT NOT NULL REFERENCES purchases_natural(id) ON UPDATE CASCADE ON DELETE CASCADE,
                amount REAL NOT NULL,
                currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS')),
                exchange_rate REAL NOT NULL,
                paid_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            INSERT INTO purchase_payments_natural(id, purchase_id, amount, currency, exchange_rate, paid_at)
            SELECT id, purchase_id, amount, currency, exchange_rate, paid_at FROM purchase_payments;

            CREATE TABLE fiados_natural (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                client_id TEXT NOT NULL REFERENCES clients_natural(nickname) ON UPDATE CASCADE ON DELETE RESTRICT,
                fiado_date TEXT NOT NULL,
                note TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            INSERT INTO fiados_natural(id, client_id, fiado_date, note, created_at)
            SELECT f.id, c.nickname, f.fiado_date, f.note, f.created_at
            FROM fiados f JOIN clients c ON c.id = f.client_id;

            CREATE TABLE fiado_items_natural (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                fiado_id INTEGER NOT NULL REFERENCES fiados_natural(id) ON DELETE CASCADE,
                product_id TEXT NOT NULL REFERENCES products_natural(name) ON UPDATE CASCADE ON DELETE RESTRICT,
                quantity REAL NOT NULL,
                unit_price_usd REAL NOT NULL
            );
            INSERT INTO fiado_items_natural(id, fiado_id, product_id, quantity, unit_price_usd)
            SELECT i.id, i.fiado_id, p.name, i.quantity, i.unit_price_usd
            FROM fiado_items i JOIN products p ON p.id = i.product_id;

            CREATE TABLE fiado_payments_natural (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                fiado_id INTEGER NOT NULL REFERENCES fiados_natural(id) ON DELETE CASCADE,
                amount REAL NOT NULL,
                currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS')),
                exchange_rate REAL NOT NULL,
                paid_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            INSERT INTO fiado_payments_natural(id, fiado_id, amount, currency, exchange_rate, paid_at)
            SELECT id, fiado_id, amount, currency, exchange_rate, paid_at FROM fiado_payments;

            CREATE TABLE productions_natural (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                product_id TEXT NOT NULL REFERENCES products_natural(name) ON UPDATE CASCADE ON DELETE RESTRICT,
                production_date TEXT NOT NULL,
                quantity REAL NOT NULL,
                cost_amount REAL NOT NULL,
                currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS')),
                exchange_rate REAL NOT NULL DEFAULT 0,
                note TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            INSERT INTO productions_natural(id, product_id, production_date, quantity, cost_amount, currency, exchange_rate, note, created_at)
            SELECT pr.id, p.name, pr.production_date, pr.quantity, pr.cost_amount, pr.currency, pr.exchange_rate, pr.note, pr.created_at
            FROM productions pr JOIN products p ON p.id = pr.product_id;
            SQL);

        foreach ([
            'purchase_items', 'purchase_payments', 'fiado_items', 'fiado_payments', 'productions',
            'purchases', 'fiados', 'suppliers', 'clients', 'products',
        ] as $table) {
            $pdo->exec("DROP TABLE {$table}");
        }
        foreach ([
            'suppliers', 'clients', 'products', 'purchases', 'purchase_items', 'purchase_payments',
            'fiados', 'fiado_items', 'fiado_payments', 'productions',
        ] as $table) {
            $pdo->exec("ALTER TABLE {$table}_natural RENAME TO {$table}");
        }
        if ($pdo->query('PRAGMA foreign_key_check')->fetchAll()) {
            throw new RuntimeException('La migración de claves naturales dejó referencias inválidas.');
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    } finally {
        if ($foreignKeysEnabled) {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }
}

function migrateRenamedColumns(PDO $pdo): void
{
    $renames = [
        'purchases' => ['supplier_id' => 'supplier_rif', 'purchases_supplier_rif' => 'supplier_rif', 'purchase_date' => 'date', 'purchase_time' => 'time'],
        'purchase_items' => ['product_id' => 'product_name'],
        'fiados' => ['client_id' => 'client_nickname', 'fiado_date' => 'date'],
        'fiado_items' => ['product_id' => 'product_name', 'unit_price_usd' => 'product_price_usd'],
        'productions' => ['product_id' => 'product_name', 'production_date' => 'date', 'cost_amount' => 'cost'],
    ];
    $pending = false;
    foreach ($renames as $table => $columns) {
        $existing = tableColumns($pdo, $table);
        foreach ($columns as $old => $new) {
            if (isset($existing[$old]) && !isset($existing[$new])) {
                $pending = true;
            }
        }
    }
    $columnsToDrop = [];
    foreach (['fiados', 'productions'] as $table) {
        $columnsToDrop[$table] = array_values(array_intersect(['note', 'created_at'], array_keys(tableColumns($pdo, $table))));
    }
    $hasColumnsToDrop = (bool)array_filter($columnsToDrop);
    if (!$pending && !$hasColumnsToDrop) {
        return;
    }

    $sqliteVersion = (string)$pdo->query('SELECT sqlite_version()')->fetchColumn();
    if (version_compare($sqliteVersion, '3.25.0', '<')) {
        throw new ApiException('Actualiza SQLite para poder migrar el esquema de compras, fiados y producciones.', 503);
    }
    $rebuildTables = version_compare($sqliteVersion, '3.35.0', '<') ? array_keys(array_filter($columnsToDrop)) : [];
    $foreignKeysEnabled = (int)$pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1;
    if ($rebuildTables && $foreignKeysEnabled) {
        $pdo->exec('PRAGMA foreign_keys = OFF');
    }

    $pdo->beginTransaction();
    try {
        foreach ($renames as $table => $columns) {
            foreach ($columns as $old => $new) {
                $existing = tableColumns($pdo, $table);
                if (isset($existing[$old]) && !isset($existing[$new])) {
                    $pdo->exec("ALTER TABLE {$table} RENAME COLUMN {$old} TO {$new}");
                }
            }
        }

        foreach ($columnsToDrop as $table => $columns) {
            if (!$columns) {
                continue;
            }
            if (in_array($table, $rebuildTables, true)) {
                if ($table === 'fiados') {
                    $pdo->exec(<<<'SQL'
                        CREATE TABLE fiados_without_legacy_columns (
                            id INTEGER PRIMARY KEY AUTOINCREMENT,
                            client_nickname TEXT NOT NULL REFERENCES clients(nickname) ON UPDATE CASCADE ON DELETE RESTRICT,
                            date TEXT NOT NULL
                        )
                        SQL);
                    $pdo->exec('INSERT INTO fiados_without_legacy_columns(id, client_nickname, date) SELECT id, client_nickname, date FROM fiados');
                    $pdo->exec('DROP TABLE fiados');
                    $pdo->exec('ALTER TABLE fiados_without_legacy_columns RENAME TO fiados');
                } else {
                    $pdo->exec(<<<'SQL'
                        CREATE TABLE productions_without_legacy_columns (
                            id INTEGER PRIMARY KEY AUTOINCREMENT,
                            product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
                            date TEXT NOT NULL,
                            quantity REAL NOT NULL,
                            cost REAL NOT NULL,
                            currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS')),
                            exchange_rate REAL NOT NULL DEFAULT 0
                        )
                        SQL);
                    $pdo->exec('INSERT INTO productions_without_legacy_columns(id, product_name, date, quantity, cost, currency, exchange_rate) SELECT id, product_name, date, quantity, cost, currency, exchange_rate FROM productions');
                    $pdo->exec('DROP TABLE productions');
                    $pdo->exec('ALTER TABLE productions_without_legacy_columns RENAME TO productions');
                }
            } else {
                foreach ($columns as $column) {
                    $pdo->exec("ALTER TABLE {$table} DROP COLUMN {$column}");
                }
            }
        }
        if ($pdo->query('PRAGMA foreign_key_check')->fetchAll()) {
            throw new RuntimeException('La migración de columnas dejó referencias inválidas.');
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    } finally {
        if ($rebuildTables && $foreignKeysEnabled) {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }
}

function googleClientId(): string
{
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

function migratePurchaseVatColumn(PDO $pdo): void
{
    if (!isset(tableColumns($pdo, 'purchases')['vat_usd'])) {
        $pdo->exec('ALTER TABLE purchases ADD COLUMN vat_usd REAL NOT NULL DEFAULT 0');
    }
}

function legacyProductId(PDO $pdo, ?int $productId, ?string $description, string $fallback, float $price = 0): int
{
    if ($productId !== null && $productId > 0) {
        $stmt = $pdo->prepare('SELECT id FROM products WHERE id = ?');
        $stmt->execute([$productId]);
        if ($stmt->fetchColumn() !== false) {
            return $productId;
        }
    }

    $name = trim((string)$description);
    if ($name === '') {
        $name = $fallback;
    }
    $stmt = $pdo->prepare('SELECT id FROM products WHERE name = ? COLLATE NOCASE');
    $stmt->execute([$name]);
    $existingId = $stmt->fetchColumn();
    if ($existingId !== false) {
        return (int)$existingId;
    }

    $stmt = $pdo->prepare('INSERT INTO products(name, price_usd) VALUES (?, ?)');
    $stmt->execute([$name, max(0, $price)]);
    return (int)$pdo->lastInsertId();
}

function migrateProductItemTables(PDO $pdo): void
{
    $purchaseColumns = tableColumns($pdo, 'purchase_items');
    $fiadoColumns = tableColumns($pdo, 'fiado_items');
    $migratePurchases = isset($purchaseColumns['description']) || (!isset($purchaseColumns['product_id']) && !isset($purchaseColumns['product_name']));
    $migrateFiados = isset($fiadoColumns['description'])
        || (!isset($fiadoColumns['product_id']) && !isset($fiadoColumns['product_name']))
        || (isset($fiadoColumns['product_id']) && !(bool)$fiadoColumns['product_id']['notnull']);
    if (!$migratePurchases && !$migrateFiados) {
        return;
    }

    $pdo->beginTransaction();
    try {
        if ($migratePurchases) {
            $productIdColumn = isset($purchaseColumns['product_id']) ? 'product_id' : 'NULL AS product_id';
            $descriptionColumn = isset($purchaseColumns['description']) ? 'description' : "'' AS description";
            $rows = $pdo->query("SELECT id, purchase_id, {$productIdColumn}, {$descriptionColumn}, quantity, subtotal, currency FROM purchase_items ORDER BY id")->fetchAll();
            $pdo->exec('CREATE TABLE purchase_items_new (id INTEGER PRIMARY KEY AUTOINCREMENT, purchase_id INTEGER NOT NULL REFERENCES purchases(id) ON DELETE CASCADE, product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE RESTRICT, quantity REAL NOT NULL, subtotal REAL NOT NULL, currency TEXT NOT NULL CHECK(currency IN (\'USD\', \'BS\')))');
            $insert = $pdo->prepare('INSERT INTO purchase_items_new(id, purchase_id, product_id, quantity, subtotal, currency) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($rows as $row) {
                $productId = legacyProductId($pdo, $row['product_id'] === null ? null : (int)$row['product_id'], $row['description'], 'Producto de compra #' . $row['id']);
                $insert->execute([$row['id'], $row['purchase_id'], $productId, $row['quantity'], $row['subtotal'], $row['currency']]);
            }
            $pdo->exec('DROP TABLE purchase_items');
            $pdo->exec('ALTER TABLE purchase_items_new RENAME TO purchase_items');
        }

        if ($migrateFiados) {
            $productIdColumn = isset($fiadoColumns['product_id']) ? 'product_id' : 'NULL AS product_id';
            $descriptionColumn = isset($fiadoColumns['description']) ? 'description' : "'' AS description";
            $rows = $pdo->query("SELECT id, fiado_id, {$productIdColumn}, {$descriptionColumn}, quantity, unit_price_usd FROM fiado_items ORDER BY id")->fetchAll();
            $pdo->exec('CREATE TABLE fiado_items_new (id INTEGER PRIMARY KEY AUTOINCREMENT, fiado_id INTEGER NOT NULL REFERENCES fiados(id) ON DELETE CASCADE, product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE RESTRICT, quantity REAL NOT NULL, unit_price_usd REAL NOT NULL)');
            $insert = $pdo->prepare('INSERT INTO fiado_items_new(id, fiado_id, product_id, quantity, unit_price_usd) VALUES (?, ?, ?, ?, ?)');
            foreach ($rows as $row) {
                $productId = legacyProductId($pdo, $row['product_id'] === null ? null : (int)$row['product_id'], $row['description'], 'Producto fiado #' . $row['id'], (float)$row['unit_price_usd']);
                $insert->execute([$row['id'], $row['fiado_id'], $productId, $row['quantity'], $row['unit_price_usd']]);
            }
            $pdo->exec('DROP TABLE fiado_items');
            $pdo->exec('ALTER TABLE fiado_items_new RENAME TO fiado_items');
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function migratePurchasesSchema(PDO $pdo): void
{
    $purchaseColumns = tableColumns($pdo, 'purchases');
    $purchaseItemsColumns = tableColumns($pdo, 'purchase_items');
    $purchasePaymentsColumns = tableColumns($pdo, 'purchase_payments');
    $needsMigration = isset($purchaseColumns['code']) || isset($purchaseColumns['business_id'])
        || isset($purchaseColumns['created_at']) || ($purchaseColumns['id']['type'] ?? '') !== 'TEXT'
        || (!isset($purchaseColumns['supplier_id']) && !isset($purchaseColumns['purchases_supplier_rif']) && !isset($purchaseColumns['supplier_rif']))
        || ($purchaseItemsColumns['purchase_id']['type'] ?? '') !== 'TEXT'
        || ($purchasePaymentsColumns['purchase_id']['type'] ?? '') !== 'TEXT';
    if (!$needsMigration) {
        return;
    }

    $purchaseIdColumn = isset($purchaseColumns['code']) ? 'code' : 'id';
    $supplierIdColumn = isset($purchaseColumns['supplier_id']) ? 'supplier_id'
        : (isset($purchaseColumns['purchases_supplier_rif']) ? 'purchases_supplier_rif'
            : (isset($purchaseColumns['supplier_rif']) ? 'supplier_rif' : 'business_id'));
    $foreignKeysEnabled = (int)$pdo->query('PRAGMA foreign_keys')->fetchColumn() === 1;
    if ($foreignKeysEnabled) {
        $pdo->exec('PRAGMA foreign_keys = OFF');
    }

    $pdo->beginTransaction();
    try {
        $pdo->exec(<<<'SQL'
            CREATE TABLE purchases_migrating (
                id TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
                supplier_id INTEGER NOT NULL REFERENCES suppliers(id) ON DELETE RESTRICT,
                purchase_date TEXT NOT NULL,
                purchase_time TEXT NOT NULL,
                exchange_rate REAL NOT NULL,
                customer_name TEXT NOT NULL,
                vat_usd REAL NOT NULL DEFAULT 0
            )
            SQL);
        $pdo->exec("INSERT INTO purchases_migrating(rowid, id, supplier_id, purchase_date, purchase_time, exchange_rate, customer_name, vat_usd) SELECT rowid, {$purchaseIdColumn}, {$supplierIdColumn}, purchase_date, purchase_time, exchange_rate, customer_name, vat_usd FROM purchases");

        $pdo->exec(<<<'SQL'
            CREATE TABLE purchase_items_migrating (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                purchase_id TEXT NOT NULL REFERENCES purchases(id) ON UPDATE CASCADE ON DELETE CASCADE,
                product_id INTEGER NOT NULL REFERENCES products(id) ON DELETE RESTRICT,
                quantity REAL NOT NULL,
                subtotal REAL NOT NULL,
                currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS'))
            )
            SQL);
        $pdo->exec("INSERT INTO purchase_items_migrating(id, purchase_id, product_id, quantity, subtotal, currency) SELECT i.id, p.{$purchaseIdColumn}, i.product_id, i.quantity, i.subtotal, i.currency FROM purchase_items i JOIN purchases p ON p.id = i.purchase_id");

        $pdo->exec(<<<'SQL'
            CREATE TABLE purchase_payments_migrating (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                purchase_id TEXT NOT NULL REFERENCES purchases(id) ON UPDATE CASCADE ON DELETE CASCADE,
                amount REAL NOT NULL,
                currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS')),
                exchange_rate REAL NOT NULL,
                paid_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        $pdo->exec("INSERT INTO purchase_payments_migrating(id, purchase_id, amount, currency, exchange_rate, paid_at) SELECT pp.id, p.{$purchaseIdColumn}, pp.amount, pp.currency, pp.exchange_rate, pp.paid_at FROM purchase_payments pp JOIN purchases p ON p.id = pp.purchase_id");

        $pdo->exec('DROP TABLE purchase_items');
        $pdo->exec('DROP TABLE purchase_payments');
        $pdo->exec('DROP TABLE purchases');
        $pdo->exec('ALTER TABLE purchases_migrating RENAME TO purchases');
        $pdo->exec('ALTER TABLE purchase_items_migrating RENAME TO purchase_items');
        $pdo->exec('ALTER TABLE purchase_payments_migrating RENAME TO purchase_payments');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_purchases_date ON purchases(purchase_date)');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    } finally {
        if ($foreignKeysEnabled) {
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
    }

    if ($pdo->query('PRAGMA foreign_key_check')->fetchAll()) {
        throw new RuntimeException('La migración de compras dejó referencias inválidas.');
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
        WITH purchase_totals AS (
            SELECT i.product_name, SUM(i.quantity) AS quantity,
                   SUM(CASE WHEN i.currency = 'BS' THEN i.subtotal / NULLIF(p.exchange_rate, 0) ELSE i.subtotal END) AS cost_usd
            FROM purchase_items i JOIN purchases p ON p.id = i.purchase_id
            GROUP BY i.product_name
        ), production_totals AS (
            SELECT product_name, SUM(quantity) AS quantity,
                   SUM(CASE WHEN currency = 'BS' THEN cost / NULLIF(exchange_rate, 0) ELSE cost END) AS cost_usd
            FROM productions GROUP BY product_name
        ), fiado_totals AS (
            SELECT product_name, SUM(quantity) AS quantity FROM fiado_items GROUP BY product_name
        )
        SELECT p.name AS id, p.name, p.price_usd,
               COALESCE(pt.quantity, 0) + COALESCE(prt.quantity, 0) - COALESCE(ft.quantity, 0) AS stock,
               CASE WHEN COALESCE(pt.quantity, 0) + COALESCE(prt.quantity, 0) > 0
                    THEN (COALESCE(pt.cost_usd, 0) + COALESCE(prt.cost_usd, 0)) /
                         (COALESCE(pt.quantity, 0) + COALESCE(prt.quantity, 0))
                    ELSE 0 END AS average_cost_usd
        FROM products p
        LEFT JOIN purchase_totals pt ON pt.product_name = p.name
        LEFT JOIN production_totals prt ON prt.product_name = p.name
        LEFT JOIN fiado_totals ft ON ft.product_name = p.name
        ORDER BY p.name
        SQL)->fetchAll();
    $users = $pdo->query('SELECT email FROM users ORDER BY email')->fetchAll();

    $purchases = $pdo->query(<<<'SQL'
        SELECT p.id, p.supplier_rif AS supplier_id, s.name AS supplier_name, p.date AS purchase_date,
               p.time AS purchase_time, p.exchange_rate, p.customer_name, p.vat_usd
        FROM purchases p JOIN suppliers s ON s.rif = p.supplier_rif
        ORDER BY p.date DESC, p.time DESC, p.rowid DESC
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

    $items = $pdo->query('SELECT i.id, i.purchase_id, i.product_name AS product_id, p.name AS description, p.price_usd, i.quantity, i.subtotal, i.currency FROM purchase_items i JOIN products p ON p.name = i.product_name ORDER BY i.id')->fetchAll();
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
               pr.cost AS cost_amount, pr.currency, pr.exchange_rate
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
    foreach ($pdo->query('SELECT i.id, i.fiado_id, i.product_name AS product_id, p.name AS description, i.quantity, i.product_price_usd AS unit_price_usd FROM fiado_items i JOIN products p ON p.name = i.product_name ORDER BY i.id')->fetchAll() as $item) {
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

    return compact('suppliers', 'clients', 'products', 'users', 'purchases', 'fiados', 'productions');
}

function availableProductStock(PDO $pdo, string $productName): float
{
    $stmt = $pdo->prepare(<<<'SQL'
        SELECT COALESCE((SELECT SUM(quantity) FROM purchase_items WHERE product_name = ?), 0) +
               COALESCE((SELECT SUM(quantity) FROM productions WHERE product_name = ?), 0) -
               COALESCE((SELECT SUM(quantity) FROM fiado_items WHERE product_name = ?), 0)
        SQL);
    $stmt->execute([$productName, $productName, $productName]);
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

function migrateGeneratedPurchaseCodes(PDO $pdo): void
{
    $rows = $pdo->query('SELECT id FROM purchases')->fetchAll();
    $exists = $pdo->prepare('SELECT 1 FROM purchases WHERE id = ? AND id <> ?');
    $update = $pdo->prepare('UPDATE purchases SET id = ? WHERE id = ?');

    foreach ($rows as $row) {
        if (!preg_match('/^COMPRA-(\d{6,}(?:-\d+)?)$/i', (string)$row['id'], $matches)) {
            continue;
        }

        $base = $matches[1];
        $candidate = $base;
        $suffix = 1;
        do {
            $exists->execute([$candidate, (string)$row['id']]);
            if ($exists->fetchColumn() === false) {
                break;
            }
            $candidate = $base . '-' . $suffix++;
        } while (true);

        $update->execute([$candidate, (string)$row['id']]);
    }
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
            foreach ($oldItems->fetchAll(PDO::FETCH_COLUMN) as $productName) {
                $stockBefore[(string)$productName] = availableProductStock($pdo, (string)$productName);
            }
            $pdo->prepare('DELETE FROM purchase_items WHERE purchase_id = ?')->execute([$id]);
        } else {
            $needsGeneratedId = $id === '';
            $temporaryId = $needsGeneratedId ? 'PENDING-' . bin2hex(random_bytes(16)) : $id;
            $stmt = $pdo->prepare('INSERT INTO purchases(id, supplier_rif, date, time, exchange_rate, customer_name, vat_usd) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$temporaryId, $supplierRif, $date, $time, $rate, $customer, $vatUsd]);
            $sequence = (int)$pdo->lastInsertId();
            $id = $temporaryId;
            if ($needsGeneratedId) {
                $id = generatedPurchaseCode($pdo, $sequence, $temporaryId);
                $pdo->prepare('UPDATE purchases SET id = ? WHERE id = ?')->execute([$id, $temporaryId]);
            }
        }
        $productLookup = $pdo->prepare('SELECT name FROM products WHERE name = ? COLLATE NOCASE');
        $productUpdate = $pdo->prepare('UPDATE products SET price_usd = ? WHERE name = ?');
        $productInsert = $pdo->prepare('INSERT INTO products(name, price_usd) VALUES (?, ?)');
        $insert = $pdo->prepare('INSERT INTO purchase_items(purchase_id, product_name, quantity, subtotal, currency) VALUES (?, ?, ?, ?, ?)');
        $itemsTotalBs = 0.0;
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new ApiException('Hay un producto de compra inválido.');
            }
            $description = text($item, 'description', 180);
            $price = numberValue($item, 'price_usd', 0);
            $productLookup->execute([$description]);
            $productName = $productLookup->fetchColumn();
            if ($productName === false) {
                $productInsert->execute([$description, $price]);
                $productName = $description;
            } else {
                $productName = (string)$productName;
                $productUpdate->execute([$price, $productName]);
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
        $unitPrice = $item['unit_price_usd'] ?? null;
        if (is_string($unitPrice)) {
            $unitPrice = trim($unitPrice);
            if (str_contains($unitPrice, ',')) {
                if (str_contains($unitPrice, '.')) {
                    throw new ApiException('Revisa los valores numéricos ingresados.');
                }
                $unitPrice = str_replace(',', '.', $unitPrice);
            }
        }
        $normalizedItems[] = [
            'product_id' => $productName,
            'quantity' => numberValue($item, 'quantity', 0.000001),
            'unit_price_usd' => numberValue(['unit_price_usd' => $unitPrice], 'unit_price_usd', 0.000001),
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

        $insert = $pdo->prepare('INSERT INTO fiado_items(fiado_id, product_name, quantity, product_price_usd) VALUES (?, ?, ?, ?)');
        foreach ($normalizedItems as $item) {
            $product = $pdo->prepare('SELECT name FROM products WHERE name = ?');
            $product->execute([$item['product_id']]);
            $productName = $product->fetchColumn();
            if ($productName === false) {
                throw new ApiException('Uno de los productos seleccionados ya no existe.');
            }
            if (availableProductStock($pdo, $item['product_id']) + 0.0000001 < $item['quantity']) {
                throw new ApiException('No hay existencias suficientes de ' . $productName . '.');
            }
            $insert->execute([$id, $item['product_id'], $item['quantity'], $item['unit_price_usd']]);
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

function productionDecimalInput(mixed $value): mixed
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

function saveProduction(PDO $pdo, array $data): int
{
    $id = (int)($data['id'] ?? 0);
    $date = validDate($data, 'production_date');
    $quantity = numberValue(['quantity' => productionDecimalInput($data['quantity'] ?? null)], 'quantity', 0.000001);
    $cost = numberValue(['cost_amount' => productionDecimalInput($data['cost_amount'] ?? null)], 'cost_amount', 0);
    $currency = currency($data);
    $rate = optionalNumberValue(['exchange_rate' => productionDecimalInput($data['exchange_rate'] ?? null)], 'exchange_rate', 0.000001) ?? 0;
    if ($currency === 'BS' && $rate <= 0) {
        throw new ApiException('Indica la tasa de producción para convertir el costo en bolívares a dólares.');
    }
    $productId = trim((string)($data['product_id'] ?? ''));
    $productName = text($data, 'product_name', 180, false);

    $pdo->beginTransaction();
    try {
        $previousProductId = '';
        if ($id > 0) {
            $current = $pdo->prepare('SELECT product_name FROM productions WHERE id = ?');
            $current->execute([$id]);
            $previousProductId = (string)$current->fetchColumn();
            if ($previousProductId === '') {
                throw new ApiException('La producción ya no existe.', 404);
            }
        }

        if ($productId === '' || $productId === '0') {
            if ($productName === '') {
                throw new ApiException('Selecciona un producto o escribe el nombre para crearlo.');
            }
            $existing = $pdo->prepare('SELECT name FROM products WHERE name = ? COLLATE NOCASE');
            $existing->execute([$productName]);
            $existingName = $existing->fetchColumn();
            if ($existingName === false) {
                $pdo->prepare('INSERT INTO products(name, price_usd) VALUES (?, 0)')->execute([$productName]);
                $productId = $productName;
            } else {
                $productId = (string)$existingName;
            }
        } else {
            $product = $pdo->prepare('SELECT name FROM products WHERE name = ?');
            $product->execute([$productId]);
            $existingName = $product->fetchColumn();
            if ($existingName === false) {
                throw new ApiException('Selecciona un producto válido.');
            }
            $productId = (string)$existingName;
        }

        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE productions SET product_name = ?, date = ?, quantity = ?, cost = ?, currency = ?, exchange_rate = ? WHERE id = ?');
            $stmt->execute([$productId, $date, $quantity, $cost, $currency, $rate, $id]);
        } else {
            $stmt = $pdo->prepare('INSERT INTO productions(product_name, date, quantity, cost, currency, exchange_rate) VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->execute([$productId, $date, $quantity, $cost, $currency, $rate]);
            $id = (int)$pdo->lastInsertId();
        }

        foreach (array_unique(array_filter([$previousProductId, $productId])) as $stockProductName) {
            if (availableProductStock($pdo, $stockProductName) < -0.0000001) {
                throw new ApiException('No puedes reducir esta producción: ya hay unidades fiadas de ' . $stockProductName . '.');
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
        case 'supplier':
            return saveSupplier($pdo, $data);
        case 'user':
            return saveUser($pdo, $data);
        case 'purchase':
            return savePurchase($pdo, $data);
        case 'fiado':
            return saveFiado($pdo, $data);
        case 'production':
            return saveProduction($pdo, $data);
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
        $usage = $pdo->prepare('SELECT 1 FROM purchase_items WHERE product_name = ? UNION ALL SELECT 1 FROM productions WHERE product_name = ? UNION ALL SELECT 1 FROM fiado_items WHERE product_name = ? LIMIT 1');
        $usage->execute([$id, $id, $id]);
        if ($usage->fetchColumn() !== false) {
            throw new ApiException('No puedes eliminar un producto registrado en compras, producción o fiados.', 409);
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
        respond(['data' => dashboardData($pdo), 'user' => publicUser($pdo, (string)$_SESSION['user_email'], $_SESSION['google_profile'] ?? []), 'csrf' => makeCsrf()]);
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
    $message = str_contains($error->getMessage(), 'UNIQUE constraint failed')
        ? 'Ya existe un registro con ese nombre, correo o identificador.'
        : (str_contains($error->getMessage(), 'FOREIGN KEY constraint failed')
            ? 'No se puede eliminar porque este registro está relacionado con otros datos.'
            : 'No se pudo guardar la información. Verifica los datos e inténtalo de nuevo.');
    error_log('Bodega database error: ' . $error->getMessage());
    respond(['error' => $message], 422);
} catch (Throwable $error) {
    error_log('Bodega API error: ' . $error->getMessage());
    respond(['error' => 'Ocurrió un error inesperado. Inténtalo de nuevo.'], 500);
}