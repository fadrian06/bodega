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
        $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute(['Cliente adelanto']);
        saveEntity($pdo, 'product', [
            'name' => 'Producto adelanto',
            'sale_price_usd' => '3,00',
            'fiado_price_usd' => '3,00',
            'initial_stock' => '10',
        ]);

        $usdFiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente adelanto',
            'fiado_date' => '2026-11-29',
            'items' => [['product_id' => 'Producto adelanto', 'quantity' => '2', 'unit_price_usd' => '3']],
            'initial_payment_amount' => '1,25',
            'initial_payment_currency' => 'USD',
        ]);
        $usdFiado = array_values(array_filter(
            dashboardData($pdo)['fiados'],
            static fn(array $fiado): bool => (int)$fiado['id'] === $usdFiadoId
        ))[0] ?? null;
        if (!$usdFiado || abs((float)$usdFiado['paid_usd'] - 1.25) > 0.0001
            || abs((float)$usdFiado['balance_usd'] - 4.75) > 0.0001) {
            throw new RuntimeException('El adelanto en dólares debe guardarse con el fiao y descontarse de su pago pendiente.');
        }

        $bsFiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente adelanto',
            'fiado_date' => '2026-11-29',
            'items' => [['product_id' => 'Producto adelanto', 'quantity' => '1', 'unit_price_usd' => '3']],
            'initial_payment_amount' => '100,50',
            'initial_payment_currency' => 'BS',
            'initial_payment_exchange_rate' => '50,25',
        ]);
        $bsPayment = $pdo->prepare('SELECT amount, currency, exchange_rate FROM fiado_payments WHERE fiado_id = ?');
        $bsPayment->execute([$bsFiadoId]);
        $payment = $bsPayment->fetch();
        $bsFiado = array_values(array_filter(
            dashboardData($pdo)['fiados'],
            static fn(array $fiado): bool => (int)$fiado['id'] === $bsFiadoId
        ))[0] ?? null;
        if (!$payment || $payment['currency'] !== 'BS' || abs((float)$payment['exchange_rate'] - 50.25) > 0.0001
            || abs((float)$payment['amount'] - 100.5) > 0.0001 || !$bsFiado
            || abs((float)$bsFiado['paid_usd'] - 2) > 0.0001) {
            throw new RuntimeException('El adelanto en bolívares debe convertirse a dólares usando la tasa indicada.');
        }

        $multiPaymentFiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente adelanto',
            'fiado_date' => '2026-11-29',
            'items' => [['product_id' => 'Producto adelanto', 'quantity' => '1', 'unit_price_usd' => '3']],
            'payments' => [
                ['amount' => '1', 'currency' => 'USD'],
                ['amount' => '25', 'currency' => 'BS', 'exchange_rate' => '50'],
            ],
        ]);
        $multiPaymentFiado = array_values(array_filter(
            dashboardData($pdo)['fiados'],
            static fn(array $fiado): bool => (int)$fiado['id'] === $multiPaymentFiadoId
        ))[0] ?? null;
        $multiPaymentCount = $pdo->prepare('SELECT COUNT(*) FROM fiado_payments WHERE fiado_id = ?');
        $multiPaymentCount->execute([$multiPaymentFiadoId]);
        if (!$multiPaymentFiado || abs((float)$multiPaymentFiado['paid_usd'] - 1.5) > 0.0001
            || abs((float)$multiPaymentFiado['balance_usd'] - 1.5) > 0.0001 || (int)$multiPaymentCount->fetchColumn() !== 2) {
            throw new RuntimeException('Al anotar un fiao debe poderse registrar más de un adelanto a la vez.');
        }

        $initialFiados = (int)$pdo->query('SELECT COUNT(*) FROM fiados')->fetchColumn();
        $initialPayments = (int)$pdo->query('SELECT COUNT(*) FROM fiado_payments')->fetchColumn();
        try {
            saveFiado($pdo, [
                'client_id' => 'Cliente adelanto',
                'fiado_date' => '2026-11-29',
                'items' => [['product_id' => 'Producto adelanto', 'quantity' => '1', 'unit_price_usd' => '3']],
                'initial_payment_amount' => '10',
                'initial_payment_currency' => 'BS',
            ]);
            throw new RuntimeException('Un adelanto en bolívares sin tasa debe rechazarse.');
        } catch (ApiException) {
        }
        if ((int)$pdo->query('SELECT COUNT(*) FROM fiados')->fetchColumn() !== $initialFiados
            || (int)$pdo->query('SELECT COUNT(*) FROM fiado_payments')->fetchColumn() !== $initialPayments) {
            throw new RuntimeException('Un adelanto inválido debe revertir también el registro del fiao.');
        }

        fwrite(STDOUT, "fiado-advance-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';