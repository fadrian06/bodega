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
            || isset($newColumns['brand']) || !isset($newColumns['brand_name']) || !isset($newColumns['presentation']) || !isset($newColumns['aliases'])
            || !isset($newColumns['initial_stock']) || isset($newColumns['purchase_name']) || isset($newColumns['official_name'])
            || (int)($newColumns['code']['pk'] ?? 0) !== 1 || (int)($newColumns['name']['pk'] ?? 0) !== 0) {
            throw new RuntimeException('El esquema debe guardar initial_stock en products y separar precios, marca y categoría.');
        }
        if ($pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'product_opening_stocks'")->fetchColumn() !== false) {
            throw new RuntimeException('El esquema nuevo no debe crear product_opening_stocks.');
        }
        $brandForeignKeys = $pdo->query('PRAGMA foreign_key_list(products)')->fetchAll();
        $brandForeignKey = array_values(array_filter($brandForeignKeys, static fn(array $key): bool => $key['table'] === 'brands' && $key['from'] === 'brand_name' && $key['to'] === 'name'))[0] ?? null;
        if (!$brandForeignKey || strtoupper((string)$brandForeignKey['on_delete']) !== 'SET NULL') {
            throw new RuntimeException('products.brand_name debe referenciar brands.name y usar ON DELETE SET NULL.');
        }

        $openingStockMigrationPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $openingStockMigrationPdo->exec('PRAGMA foreign_keys = ON');
        $openingStockMigrationPdo->exec(<<<'SQL'
            CREATE TABLE products (code TEXT PRIMARY KEY, name TEXT UNIQUE NOT NULL);
            CREATE TABLE product_opening_stocks (
                product_name TEXT PRIMARY KEY REFERENCES products(name) ON UPDATE CASCADE ON DELETE CASCADE,
                quantity REAL NOT NULL
            );
            INSERT INTO products(code, name) VALUES ('OPENING-1', 'Producto heredado con stock'), ('OPENING-2', 'Producto heredado sin stock');
            INSERT INTO product_opening_stocks(product_name, quantity) VALUES ('Producto heredado con stock', 4.25);
            SQL);
        ensureProductInitialStockColumn($openingStockMigrationPdo);
        ensureProductInitialStockColumn($openingStockMigrationPdo);
        $migratedOpeningStocks = $openingStockMigrationPdo->query('SELECT name, initial_stock FROM products ORDER BY name')->fetchAll();
        if ($migratedOpeningStocks[0]['name'] !== 'Producto heredado con stock'
            || abs((float)$migratedOpeningStocks[0]['initial_stock'] - 4.25) > 0.0001
            || $migratedOpeningStocks[1]['name'] !== 'Producto heredado sin stock'
            || abs((float)$migratedOpeningStocks[1]['initial_stock']) > 0.0001
            || $openingStockMigrationPdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'product_opening_stocks'")->fetchColumn() !== false) {
            throw new RuntimeException('La migración debe copiar el stock inicial, usar cero si no hay registro y retirar la tabla antigua.');
        }

        $brandMigrationPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $brandMigrationPdo->exec('PRAGMA foreign_keys = ON');
        $brandMigrationPdo->exec(<<<'SQL'
            CREATE TABLE brands (name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL);
            CREATE TABLE products (
                code TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
                name TEXT UNIQUE COLLATE NOCASE NOT NULL,
                fiado_price_usd REAL NOT NULL DEFAULT 0,
                sale_price_usd REAL NOT NULL DEFAULT 0,
                category_name TEXT,
                brand_name TEXT REFERENCES brands(name) ON UPDATE CASCADE ON DELETE RESTRICT,
                presentation TEXT NOT NULL DEFAULT '',
                aliases TEXT NOT NULL DEFAULT '[]',
                unit TEXT NOT NULL DEFAULT 'unit',
                allow_decimals INTEGER NOT NULL DEFAULT 1
            );
            CREATE TABLE product_opening_stocks (
                product_name TEXT PRIMARY KEY REFERENCES products(name) ON UPDATE CASCADE ON DELETE CASCADE,
                quantity REAL NOT NULL
            );
            INSERT INTO brands(name) VALUES ('Marca heredada');
            INSERT INTO products(code, name, brand_name) VALUES ('LEGACY-BRAND', 'Producto heredado', 'Marca heredada');
            INSERT INTO product_opening_stocks(product_name, quantity) VALUES ('Producto heredado', 4);
            SQL);
        ensureProductBrandNameColumn($brandMigrationPdo);
        $migratedBrandForeignKey = array_values(array_filter(
            $brandMigrationPdo->query('PRAGMA foreign_key_list(products)')->fetchAll(),
            static fn(array $key): bool => $key['table'] === 'brands' && $key['from'] === 'brand_name' && $key['to'] === 'name'
        ))[0] ?? null;
        if (!$migratedBrandForeignKey || strtoupper((string)$migratedBrandForeignKey['on_delete']) !== 'SET NULL') {
            throw new RuntimeException('La migración debe cambiar la clave foránea de marca a ON DELETE SET NULL.');
        }
        $brandMigrationPdo->exec("DELETE FROM brands WHERE name = 'Marca heredada'");
        $migratedProduct = $brandMigrationPdo->query("SELECT brand_name FROM products WHERE name = 'Producto heredado'")->fetch();
        if (!$migratedProduct || $migratedProduct['brand_name'] !== null
            || (float)$brandMigrationPdo->query("SELECT quantity FROM product_opening_stocks WHERE product_name = 'Producto heredado'")->fetchColumn() !== 4.0) {
            throw new RuntimeException('La migración debe permitir borrar la marca y conservar el producto y sus relaciones.');
        }

        $legacyPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $legacyPdo->exec("CREATE TABLE products (name TEXT PRIMARY KEY, official_name TEXT NOT NULL, price_usd REAL NOT NULL DEFAULT 0, category TEXT NOT NULL DEFAULT '', brand TEXT NOT NULL DEFAULT '')");
        $legacyPdo->exec("INSERT INTO products(name, official_name, price_usd, category, brand) VALUES ('Producto anterior', 'Producto anterior oficial', 2.5, 'Abarrotes', 'Marca anterior')");
        $legacyPdo->exec('CREATE TABLE fiado_products (id INTEGER PRIMARY KEY, product_price_usd REAL NOT NULL)');
        $legacyPdo->exec('INSERT INTO fiado_products(id, product_price_usd) VALUES (1, 3.25)');
        ensureProductPricingColumns($legacyPdo);
        ensureProductPricingColumns($legacyPdo);
        ensureProductCategoryColumn($legacyPdo);
        ensureProductMetadataColumns($legacyPdo);
        ensureProductMetadataColumns($legacyPdo);
        ensureBrandSchema($legacyPdo);
        ensureProductIdentityColumns($legacyPdo);
        ensureProductIdentityColumns($legacyPdo);
        $legacyBrandForeignKey = array_values(array_filter(
            $legacyPdo->query('PRAGMA foreign_key_list(products)')->fetchAll(),
            static fn(array $key): bool => $key['table'] === 'brands' && $key['from'] === 'brand_name' && $key['to'] === 'name'
        ))[0] ?? null;
        $legacyProduct = $legacyPdo->query("SELECT name, fiado_price_usd, sale_price_usd, category_name FROM products WHERE name = 'Producto anterior'")->fetch();
        if (!$legacyProduct || $legacyProduct['name'] !== 'Producto anterior'
            || abs((float)$legacyProduct['fiado_price_usd'] - 2.5) > 0.0001
            || abs((float)$legacyProduct['sale_price_usd'] - 2.5) > 0.0001
            || $legacyProduct['category_name'] !== 'Abarrotes'
            || !$legacyBrandForeignKey || strtoupper((string)$legacyBrandForeignKey['on_delete']) !== 'SET NULL'
            || isset(testTableColumns($legacyPdo, 'categories')['is_active'])) {
            throw new RuntimeException('La actualización debe conservar los precios y convertir la categoría sin un estado.');
        }
        $legacyProductColumns = testTableColumns($legacyPdo, 'products');
        $legacyMetadata = $legacyPdo->query("SELECT brand_name, presentation, aliases, code FROM products WHERE name = 'Producto anterior'")->fetch();
        $legacyFiadoItemColumns = testTableColumns($legacyPdo, 'fiado_products');
        $legacyFiadoPrice = (float)$legacyPdo->query('SELECT product_fiado_price_usd FROM fiado_products WHERE id = 1')->fetchColumn();
        if (isset($legacyProductColumns['price_usd']) || isset($legacyProductColumns['category']) || isset($legacyProductColumns['brand'])
            || isset($legacyProductColumns['official_name']) || $legacyMetadata['brand_name'] !== 'Marca anterior'
            || $legacyMetadata['presentation'] !== '' || json_decode($legacyMetadata['aliases'], true) !== ['Producto anterior oficial']
            || isset($legacyProductColumns['purchase_name'])
            || $legacyMetadata['code'] !== 'LEGACY-000001'
            || isset($legacyFiadoItemColumns['product_price_usd'])
            || abs($legacyFiadoPrice - 3.25) > 0.0001) {
            throw new RuntimeException('La migración debe renombrar los campos anteriores sin perder sus valores.');
        }

        $metadataPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $metadataPdo->exec('PRAGMA foreign_keys = ON');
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
        $metadataPdo->exec("INSERT INTO products(code, name, official_name, purchase_name, aliases, brand) VALUES ('PAN-001', 'Pan interno', 'Pan', 'Pan de avena', '[\"Pan integral\"]', 'Marca Pan')");
        $metadataPdo->exec("INSERT INTO products(code, name, official_name) VALUES ('PAN-002', 'Pan variante interna', 'Pan')");
        ensureProductMetadataColumns($metadataPdo);
        ensureProductMetadataColumns($metadataPdo);
        ensureBrandSchema($metadataPdo);
        ensureProductIdentityColumns($metadataPdo);
        $metadataColumns = testTableColumns($metadataPdo, 'products');
        $metadataAliases = json_decode((string)$metadataPdo->query("SELECT aliases FROM products WHERE code = 'PAN-001'")->fetchColumn(), true);
        $metadataProduct = $metadataPdo->query("SELECT brand_name FROM products WHERE code = 'PAN-001'")->fetch();
        $duplicateOfficialAliases = json_decode((string)$metadataPdo->query("SELECT aliases FROM products WHERE code = 'PAN-002'")->fetchColumn(), true);
        if (isset($metadataColumns['purchase_name']) || isset($metadataColumns['brand']) || isset($metadataColumns['official_name'])
            || $metadataProduct['brand_name'] !== 'Marca Pan' || $metadataAliases !== ['Pan de avena', 'Pan integral', 'Pan']
            || $duplicateOfficialAliases !== ['Pan']
            || validateProductAliases($metadataPdo, 'Pan interno', 'Pan interno', $metadataAliases, 'PAN-001') !== $metadataAliases) {
            throw new RuntimeException('La migración debe mover el nombre de compra y marca conservando sus valores y eliminar las columnas obsoletas.');
        }
        try {
            validateProductAliases($metadataPdo, 'Otro pan', '', ['Pan'], 'PAN-003');
            throw new RuntimeException('No debe permitirse agregar un alias que ya identifica más de un producto.');
        } catch (ApiException) {
        }

        $partialPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $partialPdo->exec('CREATE TABLE products (name TEXT PRIMARY KEY, price_usd REAL NOT NULL, fiado_price_usd REAL NOT NULL, sale_price_usd REAL NOT NULL)');
        $partialPdo->exec("INSERT INTO products(name, price_usd, fiado_price_usd, sale_price_usd) VALUES ('Producto parcial', 2.5, 3.25, 0)");
        $partialPdo->exec('CREATE TABLE fiado_products (id INTEGER PRIMARY KEY, product_price_usd REAL NOT NULL, product_fiado_price_usd REAL NOT NULL)');
        $partialPdo->exec('INSERT INTO fiado_products(id, product_price_usd, product_fiado_price_usd) VALUES (1, 4.5, 0)');
        ensureProductPricingColumns($partialPdo);
        $partialPrices = $partialPdo->query("SELECT fiado_price_usd, sale_price_usd FROM products WHERE name = 'Producto parcial'")->fetch();
        $partialFiadoPrice = (float)$partialPdo->query('SELECT product_fiado_price_usd FROM fiado_products WHERE id = 1')->fetchColumn();
        if (abs((float)$partialPrices['fiado_price_usd'] - 3.25) > 0.0001
            || abs((float)$partialPrices['sale_price_usd'] - 2.5) > 0.0001
            || abs($partialFiadoPrice - 4.5) > 0.0001
            || isset(testTableColumns($partialPdo, 'products')['price_usd'])
            || isset(testTableColumns($partialPdo, 'fiado_products')['product_price_usd'])) {
            throw new RuntimeException('La migración debe completar estados parciales conservando los dos precios.');
        }

        fwrite(STDOUT, "products-schema-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';