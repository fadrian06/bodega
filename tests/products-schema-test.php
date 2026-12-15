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
            || !isset($newColumns['initial_stock']) || !isset($newColumns['unit']) || isset($newColumns['allow_decimals'])
            || (int)($newColumns['unit']['notnull'] ?? 1) !== 0 || ($newColumns['unit']['dflt_value'] ?? null) !== null
            || isset($newColumns['purchase_name']) || isset($newColumns['official_name'])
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



        fwrite(STDOUT, "products-schema-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';