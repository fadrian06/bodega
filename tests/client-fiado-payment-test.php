<?php
declare(strict_types=1);

use App\ApiException;

putenv('BODEGA_DB_PATH=:memory:');
putenv('BODEGA_DB_DRIVER=sqlite');
putenv('BODEGA_DB_DSN=sqlite::memory:');
$_GET['action'] = 'status';
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();

register_shutdown_function(static function (): void {
    if (ob_get_level() > 0) {
        ob_end_clean();
    }

    try {
        $pdo = db();
        foreach (['Cristian', 'Otro cliente', 'Cliente Bs'] as $client) {
            $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute([$client]);
        }
        saveEntity($pdo, 'product', [
            'name' => 'Producto cobro cliente',
            'sale_price_usd' => '1',
            'fiado_price_usd' => '1',
            'initial_stock' => '100',
        ]);
        saveEntity($pdo, 'combo', [
            'name' => 'Combo cobro cliente',
            'sale_price_usd' => '5',
            'fiado_price_usd' => '4',
            'items' => [['product_name' => 'Producto cobro cliente', 'quantity' => '1']],
        ]);

        $paidFiadoId = saveFiado($pdo, [
            'client_id' => 'Cristian',
            'fiado_date' => '2026-02-01',
            'items' => [['product_id' => 'Producto cobro cliente', 'quantity' => '3', 'unit_price_usd' => '1']],
            'initial_payment_amount' => '3',
            'initial_payment_currency' => 'USD',
        ]);
        $firstFiadoId = saveFiado($pdo, [
            'client_id' => 'Cristian',
            'fiado_date' => '2026-03-01',
            'items' => [['product_id' => 'Producto cobro cliente', 'quantity' => '15', 'unit_price_usd' => '1']],
        ]);
        $secondFiadoId = saveFiado($pdo, [
            'client_id' => 'Cristian',
            'fiado_date' => '2026-03-02',
            'items' => [['product_id' => 'Producto cobro cliente', 'quantity' => '20', 'unit_price_usd' => '1']],
        ]);
        $comboFiadoId = saveFiado($pdo, [
            'client_id' => 'Cristian',
            'fiado_date' => '2026-03-03',
            'items' => [['item_type' => 'combo', 'product_id' => 'Combo cobro cliente', 'quantity' => '2', 'unit_price_usd' => '4']],
        ]);
        $otherClientFiadoId = saveFiado($pdo, [
            'client_id' => 'Otro cliente',
            'fiado_date' => '2026-03-01',
            'items' => [['product_id' => 'Producto cobro cliente', 'quantity' => '8', 'unit_price_usd' => '1']],
        ]);

        $allocations = saveClientFiadoPayment($pdo, [
            'client_id' => 'Cristian',
            'payments' => [
                ['amount' => '5', 'currency' => 'USD'],
                ['amount' => '1000', 'currency' => 'BS', 'exchange_rate' => '50'],
            ],
        ]);
        $fiadosById = array_column(dashboardData($pdo)['fiados'], null, 'id');
        if ($allocations !== 2
            || abs((float)$fiadosById[$paidFiadoId]['balance_usd']) > 0.0001
            || abs((float)$fiadosById[$firstFiadoId]['balance_usd']) > 0.0001
            || abs((float)$fiadosById[$secondFiadoId]['balance_usd'] - 10) > 0.0001
            || abs((float)$fiadosById[$comboFiadoId]['balance_usd'] - 8) > 0.0001
            || abs((float)$fiadosById[$otherClientFiadoId]['balance_usd'] - 8) > 0.0001) {
            throw new RuntimeException('El cobro de $25 debe pagar primero el fiado de $15 y abonar $10 al siguiente, sin afectar otras cuentas.');
        }
        $payments = $pdo->query('SELECT fiado_id, amount, currency, exchange_rate FROM fiado_payments ORDER BY id')->fetchAll();
        $clientPayments = array_values(array_filter(
            $payments,
            static fn(array $payment): bool => in_array((int)$payment['fiado_id'], [$firstFiadoId, $secondFiadoId], true)
        ));
        if (count($clientPayments) !== 3
            || (int)$clientPayments[0]['fiado_id'] !== $firstFiadoId || (float)$clientPayments[0]['amount'] !== 5.0
            || (int)$clientPayments[1]['fiado_id'] !== $firstFiadoId || (float)$clientPayments[1]['amount'] !== 500.0
            || (int)$clientPayments[2]['fiado_id'] !== $secondFiadoId || (float)$clientPayments[2]['amount'] !== 500.0
            || $clientPayments[0]['currency'] !== 'USD' || $clientPayments[1]['currency'] !== 'BS' || $clientPayments[2]['currency'] !== 'BS'
            || abs((float)$clientPayments[1]['exchange_rate'] - 50) > 0.0001 || abs((float)$clientPayments[2]['exchange_rate'] - 50) > 0.0001) {
            throw new RuntimeException('Cada abono debe conservar su moneda y distribuirse en orden entre los fiados pendientes.');
        }

        $bsFirstId = saveFiado($pdo, [
            'client_id' => 'Cliente Bs',
            'fiado_date' => '2026-03-01',
            'items' => [['product_id' => 'Producto cobro cliente', 'quantity' => '10', 'unit_price_usd' => '1']],
        ]);
        $bsSecondId = saveFiado($pdo, [
            'client_id' => 'Cliente Bs',
            'fiado_date' => '2026-03-02',
            'items' => [['product_id' => 'Producto cobro cliente', 'quantity' => '10', 'unit_price_usd' => '1']],
        ]);
        if (saveClientFiadoPayment($pdo, [
            'client_id' => 'Cliente Bs',
            'payments' => [
                ['amount' => '500', 'currency' => 'BS', 'exchange_rate' => '50'],
                ['amount' => '250', 'currency' => 'BS', 'exchange_rate' => '50'],
            ],
        ]) !== 2) {
            throw new RuntimeException('El pago en bolívares debe repartirse entre las cuentas pendientes.');
        }
        $bsPayments = $pdo->prepare('SELECT fiado_id, amount, currency, exchange_rate FROM fiado_payments WHERE fiado_id IN (?, ?) ORDER BY fiado_id');
        $bsPayments->execute([$bsFirstId, $bsSecondId]);
        $bsRows = $bsPayments->fetchAll();
        $fiadosById = array_column(dashboardData($pdo)['fiados'], null, 'id');
        if (count($bsRows) !== 2 || (float)$bsRows[0]['amount'] !== 500.0 || (float)$bsRows[1]['amount'] !== 250.0
            || $bsRows[0]['currency'] !== 'BS' || $bsRows[1]['currency'] !== 'BS'
            || abs((float)$bsRows[0]['exchange_rate'] - 50) > 0.0001 || abs((float)$bsRows[1]['exchange_rate'] - 50) > 0.0001
            || abs((float)$fiadosById[$bsFirstId]['balance_usd']) > 0.0001
            || abs((float)$fiadosById[$bsSecondId]['balance_usd'] - 5) > 0.0001) {
            throw new RuntimeException('Los pagos en bolívares deben conservar la moneda y tasa y aplicarse en orden.');
        }

        $paymentCount = (int)$pdo->query('SELECT COUNT(*) FROM fiado_payments')->fetchColumn();
        try {
            saveClientFiadoPayment($pdo, ['client_id' => 'Cristian', 'payments' => [['amount' => '100', 'currency' => 'USD']]]);
            throw new RuntimeException('No debe permitirse cobrar más que la deuda pendiente del cliente.');
        } catch (ApiException) {
        }
        if ((int)$pdo->query('SELECT COUNT(*) FROM fiado_payments')->fetchColumn() !== $paymentCount) {
            throw new RuntimeException('Un cobro superior a la deuda debe revertirse sin registrar pagos parciales.');
        }

        fwrite(STDOUT, "client-fiado-payment-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';