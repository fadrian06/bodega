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
            || !isset($newColumns['category']) || (int)($newColumns['name']['pk'] ?? 0) !== 1) {
            throw new RuntimeException('El esquema nuevo de productos debe incluir categoría, usar el nombre como clave primaria y no incluir id, stock ni created_at.');
        }

        $legacyPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $legacyPdo->exec("CREATE TABLE products (name TEXT PRIMARY KEY, price_usd REAL NOT NULL DEFAULT 0)");
        $legacyPdo->exec("INSERT INTO products(name, price_usd) VALUES ('Producto anterior', 2.5)");
        ensureProductCategoryColumn($legacyPdo);
        $legacyProduct = $legacyPdo->query("SELECT name, price_usd, category FROM products WHERE name = 'Producto anterior'")->fetch();
        if (!$legacyProduct || $legacyProduct['name'] !== 'Producto anterior'
            || abs((float)$legacyProduct['price_usd'] - 2.5) > 0.0001 || $legacyProduct['category'] !== '') {
            throw new RuntimeException('La actualización de esquema debe conservar productos previos y asignarles una categoría vacía.');
        }

        fwrite(STDOUT, "products-schema-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';