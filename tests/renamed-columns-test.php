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
        $expectedColumns = [
            'purchases' => ['supplier_rif', 'date', 'time'],
            'purchase_items' => ['product_name'],
            'fiados' => ['client_nickname', 'date'],
            'fiado_items' => ['product_name', 'product_fiado_price_usd'],
            'productions' => ['product_name', 'date', 'cost'],
        ];
        $removedColumns = [
            'purchases' => ['supplier_id', 'purchases_supplier_rif', 'purchase_date', 'purchase_time'],
            'purchase_items' => ['product_id'],
            'fiados' => ['client_id', 'fiado_date', 'note', 'created_at'],
            'fiado_items' => ['product_id', 'unit_price_usd', 'product_price_usd'],
            'productions' => ['product_id', 'production_date', 'cost_amount', 'note', 'created_at'],
        ];
        foreach ($expectedColumns as $table => $columns) {
            $actual = testTableColumns($pdo, $table);
            foreach ($columns as $column) {
                if (!isset($actual[$column])) {
                    throw new RuntimeException("Falta {$table}.{$column} en el esquema actual.");
                }
            }
            foreach ($removedColumns[$table] as $column) {
                if (isset($actual[$column])) {
                    throw new RuntimeException("La columna {$table}.{$column} debería haberse eliminado o renombrado.");
                }
            }
        }

        fwrite(STDOUT, "renamed-columns-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';