<?php
declare(strict_types=1);

require __DIR__ . '/schema-test-helpers.php';

putenv('BODEGA_DB_PATH=:memory:');
$_GET['action'] = 'status';
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();

register_shutdown_function(static function (): void {
    if (ob_get_level() > 0) {
        ob_end_clean();
    }

    try {
        $pdo = db();
        $newColumns = testTableColumns($pdo, 'products');
        if (isset($newColumns['id']) || isset($newColumns['stock']) || isset($newColumns['created_at'])
            || isset($newColumns['price_usd']) || !isset($newColumns['fiado_price_usd'])
            || !isset($newColumns['sale_price_usd']) || isset($newColumns['category']) || !isset($newColumns['category_name'])
            || !isset($newColumns['brand']) || !isset($newColumns['presentation']) || !isset($newColumns['aliases'])
            || isset($newColumns['purchase_name']) || !isset($newColumns['official_name'])
            || (int)($newColumns['code']['pk'] ?? 0) !== 1 || (int)($newColumns['name']['pk'] ?? 0) !== 0) {
            throw new RuntimeException('El esquema debe separar precios, categorías y datos descriptivos sin id, stock ni created_at.');
        }

        $legacyPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $legacyPdo->exec("CREATE TABLE products (name TEXT PRIMARY KEY, price_usd REAL NOT NULL DEFAULT 0, category TEXT NOT NULL DEFAULT '')");
        $legacyPdo->exec("INSERT INTO products(name, price_usd, category) VALUES ('Producto anterior', 2.5, 'Abarrotes')");
        $legacyPdo->exec('CREATE TABLE fiado_items (id INTEGER PRIMARY KEY, product_price_usd REAL NOT NULL)');
        $legacyPdo->exec('INSERT INTO fiado_items(id, product_price_usd) VALUES (1, 3.25)');
        ensureProductPricingColumns($legacyPdo);
        ensureProductPricingColumns($legacyPdo);
        ensureProductCategoryColumn($legacyPdo);
        ensureProductMetadataColumns($legacyPdo);
        ensureProductMetadataColumns($legacyPdo);
        ensureProductIdentityColumns($legacyPdo);
        ensureProductIdentityColumns($legacyPdo);
        $legacyProduct = $legacyPdo->query("SELECT name, fiado_price_usd, sale_price_usd, category_name FROM products WHERE name = 'Producto anterior'")->fetch();
        if (!$legacyProduct || $legacyProduct['name'] !== 'Producto anterior'
            || abs((float)$legacyProduct['fiado_price_usd'] - 2.5) > 0.0001
            || abs((float)$legacyProduct['sale_price_usd'] - 2.5) > 0.0001
            || $legacyProduct['category_name'] !== 'Abarrotes'
            || $legacyPdo->query("SELECT is_active FROM categories WHERE name = 'Abarrotes'")->fetchColumn() != 1) {
            throw new RuntimeException('La actualización debe conservar los precios y convertir la categoría en una referencia activa.');
        }
        $legacyProductColumns = testTableColumns($legacyPdo, 'products');
        $legacyMetadata = $legacyPdo->query("SELECT brand, presentation, aliases, code, official_name FROM products WHERE name = 'Producto anterior'")->fetch();
        $legacyFiadoItemColumns = testTableColumns($legacyPdo, 'fiado_items');
        $legacyFiadoPrice = (float)$legacyPdo->query('SELECT product_fiado_price_usd FROM fiado_items WHERE id = 1')->fetchColumn();
        if (isset($legacyProductColumns['price_usd']) || isset($legacyProductColumns['category'])
            || $legacyMetadata['brand'] !== '' || $legacyMetadata['presentation'] !== '' || $legacyMetadata['aliases'] !== '[]'
            || isset($legacyProductColumns['purchase_name'])
            || $legacyMetadata['code'] !== 'LEGACY-000001' || $legacyMetadata['official_name'] !== 'Producto anterior'
            || isset($legacyFiadoItemColumns['product_price_usd'])
            || abs($legacyFiadoPrice - 3.25) > 0.0001) {
            throw new RuntimeException('La migración debe renombrar los campos anteriores sin perder sus valores.');
        }

        $metadataPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $metadataPdo->exec(<<<'SQL'
            CREATE TABLE products (
                code TEXT PRIMARY KEY,
                name TEXT NOT NULL UNIQUE,
                official_name TEXT NOT NULL,
                purchase_name TEXT NOT NULL DEFAULT '',
                aliases TEXT NOT NULL DEFAULT '[]',
                brand TEXT NOT NULL DEFAULT '',
                presentation TEXT NOT NULL DEFAULT ''
            )
            SQL);
        $metadataPdo->exec("INSERT INTO products(code, name, official_name, purchase_name, aliases) VALUES ('PAN-001', 'Pan interno', 'Pan', 'Pan de avena', '[\"Pan integral\"]')");
        ensureProductMetadataColumns($metadataPdo);
        ensureProductMetadataColumns($metadataPdo);
        $metadataColumns = testTableColumns($metadataPdo, 'products');
        $metadataAliases = json_decode((string)$metadataPdo->query("SELECT aliases FROM products WHERE code = 'PAN-001'")->fetchColumn(), true);
        if (isset($metadataColumns['purchase_name']) || $metadataAliases !== ['Pan de avena', 'Pan integral']) {
            throw new RuntimeException('La migración debe mover el nombre de compra a aliases y eliminar su columna obsoleta.');
        }

        $partialPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $partialPdo->exec('CREATE TABLE products (name TEXT PRIMARY KEY, price_usd REAL NOT NULL, fiado_price_usd REAL NOT NULL, sale_price_usd REAL NOT NULL)');
        $partialPdo->exec("INSERT INTO products(name, price_usd, fiado_price_usd, sale_price_usd) VALUES ('Producto parcial', 2.5, 3.25, 0)");
        $partialPdo->exec('CREATE TABLE fiado_items (id INTEGER PRIMARY KEY, product_price_usd REAL NOT NULL, product_fiado_price_usd REAL NOT NULL)');
        $partialPdo->exec('INSERT INTO fiado_items(id, product_price_usd, product_fiado_price_usd) VALUES (1, 4.5, 0)');
        ensureProductPricingColumns($partialPdo);
        $partialPrices = $partialPdo->query("SELECT fiado_price_usd, sale_price_usd FROM products WHERE name = 'Producto parcial'")->fetch();
        $partialFiadoPrice = (float)$partialPdo->query('SELECT product_fiado_price_usd FROM fiado_items WHERE id = 1')->fetchColumn();
        if (abs((float)$partialPrices['fiado_price_usd'] - 3.25) > 0.0001
            || abs((float)$partialPrices['sale_price_usd'] - 2.5) > 0.0001
            || abs($partialFiadoPrice - 4.5) > 0.0001
            || isset(testTableColumns($partialPdo, 'products')['price_usd'])
            || isset(testTableColumns($partialPdo, 'fiado_items')['product_price_usd'])) {
            throw new RuntimeException('La migración debe completar estados parciales conservando los dos precios.');
        }

        fwrite(STDOUT, "products-schema-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';