<?php
declare(strict_types=1);

use App\ApiException;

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
        $purchaseId = savePurchase($pdo, [
            'supplier_id' => 'J-12345678-9',
            'purchase_date' => '2026-11-27',
            'purchase_time' => '',
            'exchange_rate' => '919.82',
            'customer_name' => '',
            'vat_bs' => '24200.46',
            'initial_payment_amount' => '448301.87',
            'initial_payment_currency' => 'BS',
            'items' => [[
                'description' => 'Compra con IVA incluido',
                'product_code' => 'VAT-INCLUDED-ITEM',
                'sale_price_usd' => '1',
                'fiado_price_usd' => '1',
                'quantity' => '1',
                'subtotal' => '448301.26',
                'currency' => 'BS',
            ]],
        ]);

        $purchase = null;
        foreach (dashboardData($pdo)['purchases'] as $row) {
            if ((string)$row['id'] === $purchaseId) {
                $purchase = $row;
                break;
            }
        }
        if ($purchase === null) {
            throw new RuntimeException('No se encontró la compra creada para la prueba.');
        }

        $assertNear = static function (float $actual, float $expected, string $field): void {
            if (abs($actual - $expected) > 0.01) {
                throw new RuntimeException("{$field}: esperado {$expected}, recibido {$actual}.");
            }
        };
        $assertNear((float)$purchase['total_usd'], 487.38, 'Total con IVA incluido USD');
        $assertNear((float)$purchase['net_usd'], 461.07, 'Total neto USD');
        $assertNear((float)$purchase['vat_usd'], 26.31, 'IVA USD');
        $assertNear((float)$purchase['total_bs'], 448301.26, 'Total con IVA incluido Bs');
        $assertNear((float)$purchase['net_bs'], 424100.80, 'Total neto Bs');
        $assertNear((float)$purchase['balance_usd'], 0, 'Saldo luego de pagar el total estimado');

        try {
            savePurchase($pdo, [
                'supplier_id' => 'J-12345678-9',
                'purchase_date' => '2026-11-27',
                'exchange_rate' => '919.82',
                'vat_bs' => '448301.27',
                'items' => [[
                    'description' => 'Compra con IVA incluido',
                    'product_code' => 'VAT-INCLUDED-ITEM',
                    'sale_price_usd' => '1',
                    'fiado_price_usd' => '1',
                    'quantity' => '1',
                    'subtotal' => '448301.26',
                    'currency' => 'BS',
                ]],
            ]);
            throw new RuntimeException('Se aceptó un I.V.A. mayor que el total estimado.');
        } catch (ApiException $error) {
            if (!str_contains($error->getMessage(), 'no puede superar')) {
                throw $error;
            }
        }

        fwrite(STDOUT, "vat-inclusive-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';