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
            'purchases' => [
                ['id' => 'FAC-1', 'supplier_id' => 'S-1', 'supplier_name' => 'Proveedor Alfa', 'items' => [], 'purchase_date' => '2026-11-25', 'total_usd' => 10],
                ['id' => 'FAC-2', 'supplier_id' => 'S-2', 'supplier_name' => 'Proveedor Beta', 'items' => [], 'purchase_date' => '2026-11-26', 'total_usd' => 12],
                ['id' => 'FAC-3', 'supplier_id' => 'S-1', 'supplier_name' => 'Proveedor Alfa', 'items' => [], 'purchase_date' => '2026-11-27', 'total_usd' => 15],
            ],
            'sales' => [],
            'fiados' => [
                ['id' => 1, 'client_id' => 'Cliente A', 'client_name' => 'Cliente A', 'items' => [], 'fiado_date' => '2026-11-25', 'balance_usd' => 4, 'paid_usd' => 0],
                ['id' => 2, 'client_id' => 'Cliente A', 'client_name' => 'Cliente A', 'items' => [], 'fiado_date' => '2026-11-26', 'balance_usd' => 1, 'paid_usd' => 0],
                ['id' => 3, 'client_id' => 'Cliente B', 'client_name' => 'Cliente B', 'items' => [], 'fiado_date' => '2026-11-27', 'balance_usd' => 0.006, 'paid_usd' => 0],
                ['id' => 4, 'client_id' => 'Cliente C', 'client_name' => 'Cliente C', 'items' => [], 'fiado_date' => '2026-11-28', 'balance_usd' => 0.005, 'paid_usd' => 0],
            ],
            'products' => [],
            'productions' => [],
            'withdrawals' => [],
            'suppliers' => [['id' => 'S-1'], ['id' => 'S-2']],
            'clients' => [['id' => 'Cliente A'], ['id' => 'Cliente B'], ['id' => 'Cliente C']],
        ];
        $overview = dashboardOverview($data);
        if ($overview['most_frequent_supplier_name'] !== 'Proveedor Alfa'
            || $overview['most_frequent_supplier_purchase_count'] !== 2) {
            throw new RuntimeException('El resumen debe mostrar al proveedor con más compras y su frecuencia.');
        }
        if ($overview['clients_with_fiados_count'] !== 2) {
            throw new RuntimeException('El resumen debe contar clientes únicos con saldo pendiente y excluir saldos cerrados o insignificantes.');
        }

        $data['purchases'] = [
            ['id' => 'FAC-1', 'supplier_id' => 'S-1', 'supplier_name' => 'Proveedor Alfa', 'items' => [], 'purchase_date' => '2026-11-25', 'total_usd' => 10],
            ['id' => 'FAC-2', 'supplier_id' => 'S-2', 'supplier_name' => 'Proveedor Beta', 'items' => [], 'purchase_date' => '2026-11-26', 'total_usd' => 12],
        ];
        $tiedOverview = dashboardOverview($data);
        if ($tiedOverview['most_frequent_supplier_name'] !== 'Proveedor Alfa') {
            throw new RuntimeException('Los proveedores empatados deben resolverse de forma estable por nombre.');
        }

        $data['purchases'] = [];
        $emptyOverview = dashboardOverview($data);
        if ($emptyOverview['most_frequent_supplier_name'] !== null || $emptyOverview['most_frequent_supplier_purchase_count'] !== 0) {
            throw new RuntimeException('Sin compras, el resumen no debe inventar un proveedor frecuente.');
        }

        fwrite(STDOUT, "dashboard-metrics-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';