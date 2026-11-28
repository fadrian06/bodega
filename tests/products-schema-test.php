<?php
declare(strict_types=1);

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
        $newColumns = tableColumns($pdo, 'products');
        if (isset($newColumns['id']) || isset($newColumns['stock']) || isset($newColumns['created_at'])
            || (int)($newColumns['name']['pk'] ?? 0) !== 1) {
            throw new RuntimeException('El esquema nuevo de productos debe usar el nombre como clave primaria y no incluir id, stock ni created_at.');
        }

        $existingDatabase = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $existingDatabase->exec('PRAGMA foreign_keys = ON');
        $existingDatabase->exec(<<<'SQL'
            CREATE TABLE products (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL UNIQUE COLLATE NOCASE,
                price_usd REAL NOT NULL DEFAULT 0,
                stock REAL NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE purchase_items (product_id INTEGER NOT NULL REFERENCES products(id));
            CREATE TABLE fiado_items (product_id INTEGER NOT NULL REFERENCES products(id));
            CREATE TABLE productions (product_id INTEGER NOT NULL REFERENCES products(id));
            INSERT INTO products(id, name, price_usd, stock) VALUES (17, 'Queso', 2.5, 99);
            INSERT INTO purchase_items(product_id) VALUES (17);
            INSERT INTO fiado_items(product_id) VALUES (17);
            INSERT INTO productions(product_id) VALUES (17);
            SQL);

        migrateProductsSchema($existingDatabase);
        $columns = tableColumns($existingDatabase, 'products');
        $product = $existingDatabase->query('SELECT id, name, price_usd FROM products')->fetch();
        $references = (int)$existingDatabase->query('SELECT COUNT(*) FROM purchase_items WHERE product_id = 17')->fetchColumn()
            + (int)$existingDatabase->query('SELECT COUNT(*) FROM fiado_items WHERE product_id = 17')->fetchColumn()
            + (int)$existingDatabase->query('SELECT COUNT(*) FROM productions WHERE product_id = 17')->fetchColumn();
        if (isset($columns['stock']) || isset($columns['created_at']) || (int)($product['id'] ?? 0) !== 17
            || ($product['name'] ?? '') !== 'Queso' || (float)($product['price_usd'] ?? 0) !== 2.5
            || $references !== 3 || $existingDatabase->query('PRAGMA foreign_key_check')->fetchAll()) {
            throw new RuntimeException('La migración debe quitar las columnas y conservar productos y sus relaciones.');
        }

        fwrite(STDOUT, "products-schema-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';