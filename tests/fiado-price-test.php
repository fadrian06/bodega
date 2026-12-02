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
        $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)')->execute(['Proveedor de prueba', 'J-12345678-9']);
        $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute(['Cliente de prueba']);
        $pdo->prepare('INSERT INTO products(code, name, official_name, fiado_price_usd, sale_price_usd) VALUES (?, ?, ?, ?, ?)')->execute(['FIADO-PRODUCT-1', 'Producto de prueba', 'Producto de prueba', 1.24, 2.5]);
        $pdo->prepare('INSERT INTO purchases(id, supplier_rif, date, time, exchange_rate, customer_name, vat_usd) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute(['TEST-1', 'J-12345678-9', '2026-11-27', '', 0, '', 0]);
        $purchaseId = 'TEST-1';
        $pdo->prepare('INSERT INTO purchase_items(purchase_id, product_name, purchase_name, quantity, subtotal, currency) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$purchaseId, 'Producto de prueba', 'Producto de prueba', 10, 12.4, 'USD']);

        $fiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente de prueba',
            'fiado_date' => '2026-11-27',
            'items' => [[
                'product_id' => 'Producto de prueba',
                'quantity' => '1',
                'unit_price_usd' => '1,24',
            ]],
        ]);

        $assertNear = static function (float $actual, float $expected, string $field): void {
            if (abs($actual - $expected) > 0.0001) {
                throw new RuntimeException("{$field}: esperado {$expected}, recibido {$actual}.");
            }
        };
        $getFiado = static function (int $id) use ($pdo): array {
            foreach (dashboardData($pdo)['fiados'] as $fiado) {
                if ((int)$fiado['id'] === $id) {
                    return $fiado;
                }
            }
            throw new RuntimeException('No se encontró el fiao de prueba.');
        };

        $fiado = $getFiado($fiadoId);
        $assertNear((float)$fiado['items'][0]['unit_price_usd'], 1.24, 'Precio inicial');
        $assertNear((float)$fiado['total_usd'], 1.24, 'Total inicial');

        saveFiado($pdo, [
            'id' => $fiadoId,
            'client_id' => 'Cliente de prueba',
            'fiado_date' => '2026-11-27',
            'items' => [[
                'product_id' => 'Producto de prueba',
                'quantity' => '1',
                'unit_price_usd' => '1,50',
            ]],
        ]);

        $fiado = $getFiado($fiadoId);
        $assertNear((float)$fiado['items'][0]['unit_price_usd'], 1.5, 'Precio actualizado');
        $assertNear((float)$fiado['total_usd'], 1.5, 'Total actualizado');
        $assertNear(availableProductStock($pdo, 'Producto de prueba'), 9, 'Stock luego de editar');

        fwrite(STDOUT, "fiado-price-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';