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
        foreach (['suppliers' => 'rif', 'clients' => 'nickname', 'products' => 'code'] as $table => $key) {
            $columns = testTableColumns($pdo, $table);
            if (isset($columns['id']) || ($columns[$key]['type'] ?? '') !== 'TEXT' || (int)($columns[$key]['pk'] ?? 0) !== 1) {
                throw new RuntimeException("{$table} debe usar {$key} como clave primaria textual y no tener id.");
            }
        }
        $productColumns = testTableColumns($pdo, 'products');
        if (isset($productColumns['official_name']) || !isset($productColumns['brand_name']) || (int)($productColumns['name']['pk'] ?? 0) !== 0) {
            throw new RuntimeException('products.name no debe ser clave primaria ni conservar official_name, y brand_name debe existir.');
        }

        fwrite(STDOUT, "natural-primary-keys-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';