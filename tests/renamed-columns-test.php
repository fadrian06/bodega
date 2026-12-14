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
            'purchase_products' => ['product_name', 'purchase_combo_id'],
            'fiados' => ['client_nickname', 'date'],
            'fiado_products' => ['product_name', 'product_fiado_price_usd'],
            'fiado_combos' => ['combo_fiado_price_usd'],
            'fiado_combo_products' => ['fiado_combo_item_id', 'product_name', 'quantity'],
            'productions' => ['product_name', 'date'],
            'production_inputs' => ['unit_cost_usd'],
        ];
        $removedColumns = [
            'purchases' => ['supplier_id', 'purchases_supplier_rif', 'purchase_date', 'purchase_time'],
            'purchase_products' => ['product_id', 'combo_item_id'],
            'fiados' => ['client_id', 'fiado_date', 'note', 'created_at'],
            'fiado_products' => ['product_id', 'unit_price_usd', 'product_price_usd'],
            'fiado_combos' => ['product_fiado_price_usd'],
            'fiado_combo_products' => [],
            'productions' => ['product_id', 'production_date', 'cost', 'currency', 'exchange_rate', 'cost_amount', 'note', 'created_at'],
            'production_inputs' => [],
        ];
        $tableNames = array_map('strval', $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN));
        if (in_array('purchase_items', $tableNames, true) || in_array('purchase_combo_items', $tableNames, true)
            || !in_array('purchase_products', $tableNames, true) || !in_array('purchase_combos', $tableNames, true)
            || in_array('fiado_items', $tableNames, true) || !in_array('fiado_products', $tableNames, true)
            || in_array('fiado_combo_items', $tableNames, true) || in_array('fiado_combo_item_products', $tableNames, true)
            || !in_array('fiado_combos', $tableNames, true) || !in_array('fiado_combo_products', $tableNames, true)) {
            throw new RuntimeException('El esquema debe usar los nombres actuales de las tablas de fiados.');
        }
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

require dirname(__DIR__) . '/routes/api.php';