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
        $data = [
            'purchases' => [['id' => 'FAC-1', 'supplier_name' => 'Proveedor', 'items' => [], 'purchase_date' => '2026-11-25', 'total_usd' => 12]],
            'sales' => [['id' => 2, 'item_count' => 1, 'sale_date' => '2026-11-26', 'total_usd' => 15]],
            'fiados' => [['id' => 3, 'client_name' => 'Cliente', 'items' => [], 'fiado_date' => '2026-11-27', 'balance_usd' => 4, 'paid_usd' => 0]],
            'productions' => [['id' => 4, 'product_name' => 'Pan', 'quantity' => 2, 'production_date' => '2026-11-28', 'total_cost_usd' => 5]],
            'withdrawals' => [['id' => 5, 'product_name' => 'Harina', 'item_type' => 'product', 'quantity' => 1, 'reason' => 'gift', 'withdrawal_date' => '2026-11-29']],
            'products' => [],
            'suppliers' => [],
            'clients' => [],
        ];
        $data['dashboard'] = dashboardOverview($data);
        $types = array_column($data['dashboard']['latest'], 'type');
        if ($types !== ['withdrawal', 'production', 'fiado', 'sale', 'purchase']) {
            throw new RuntimeException('El resumen no reúne todos los tipos de movimiento en orden cronológico.');
        }

        $salesOnly = filterDashboardData($data, ['dashboard', 'sales']);
        if (array_column($salesOnly['dashboard']['latest'], 'type') !== ['sale']
            || $salesOnly['purchases'] !== [] || $salesOnly['withdrawals'] !== []) {
            throw new RuntimeException('El filtrado por permisos expone movimientos de otras secciones.');
        }

        $withdrawalsOnly = filterDashboardData($data, ['dashboard', 'withdrawals']);
        if (array_column($withdrawalsOnly['dashboard']['latest'], 'type') !== ['withdrawal']) {
            throw new RuntimeException('El historial no respeta el permiso individual de Retiros.');
        }

        fwrite(STDOUT, "movements-history-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';