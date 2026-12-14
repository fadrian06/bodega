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
        $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute(['Cliente para combinar']);
        $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute(['Otro cliente']);
        saveEntity($pdo, 'product', [
            'name' => 'Producto para combinar',
            'sale_price_usd' => '3',
            'fiado_price_usd' => '2',
            'initial_stock' => '20',
        ]);
        saveEntity($pdo, 'combo', [
            'name' => 'Combo para combinar',
            'sale_price_usd' => '5',
            'fiado_price_usd' => '4',
            'items' => [['product_name' => 'Producto para combinar', 'quantity' => '2']],
        ]);

        $firstId = saveFiado($pdo, [
            'client_id' => 'Cliente para combinar',
            'fiado_date' => '2026-12-01',
            'items' => [['product_id' => 'Producto para combinar', 'quantity' => '2', 'unit_price_usd' => '2']],
            'initial_payment_amount' => '0,5',
            'initial_payment_currency' => 'USD',
        ]);
        saveFiado($pdo, [
            'client_id' => 'Cliente para combinar',
            'fiado_date' => '2026-12-01',
            'items' => [['item_type' => 'combo', 'product_id' => 'Combo para combinar', 'quantity' => '1', 'unit_price_usd' => '4']],
            'payments' => [['amount' => '100', 'currency' => 'BS', 'exchange_rate' => '50']],
        ]);
        saveFiado($pdo, [
            'client_id' => 'Cliente para combinar',
            'fiado_date' => '2026-12-01',
            'items' => [['product_id' => 'Producto para combinar', 'quantity' => '1', 'unit_price_usd' => '2']],
        ]);
        $differentDateId = saveFiado($pdo, [
            'client_id' => 'Cliente para combinar',
            'fiado_date' => '2026-12-02',
            'items' => [['product_id' => 'Producto para combinar', 'quantity' => '1', 'unit_price_usd' => '2']],
        ]);
        $differentClientId = saveFiado($pdo, [
            'client_id' => 'Otro cliente',
            'fiado_date' => '2026-12-01',
            'items' => [['product_id' => 'Producto para combinar', 'quantity' => '1', 'unit_price_usd' => '2']],
        ]);

        $paymentRows = $pdo->query('SELECT id, fiado_id, amount, currency, exchange_rate, paid_at FROM fiado_payments ORDER BY id')->fetchAll();
        $comboItems = $pdo->query('SELECT id, fiado_id, combo_name, quantity, combo_fiado_price_usd FROM fiado_combos')->fetchAll();
        $comboSnapshot = $pdo->query('SELECT fiado_combo_item_id, product_name, quantity FROM fiado_combo_products')->fetchAll();

        if (combineFiados($pdo, ['id' => $firstId]) !== $firstId) {
            throw new RuntimeException('La combinación debe conservar el identificador del fiado elegido.');
        }

        $fiadoIds = $pdo->query('SELECT id FROM fiados ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        if (array_map('intval', $fiadoIds) !== [$firstId, $differentDateId, $differentClientId]) {
            throw new RuntimeException('Solo deben quedar el fiado combinado y los fiados de otro cliente o fecha.');
        }
        $itemOwners = $pdo->query('SELECT DISTINCT fiado_id FROM fiado_products ORDER BY fiado_id')->fetchAll(PDO::FETCH_COLUMN);
        if (array_map('intval', $itemOwners) !== [$firstId, $differentDateId, $differentClientId]) {
            throw new RuntimeException('Los artículos deben moverse a la cuenta combinada sin alterar los otros fiados.');
        }
        if ((int)$pdo->query('SELECT COUNT(*) FROM fiado_products WHERE fiado_id = ' . $firstId)->fetchColumn() !== 2
            || (int)$pdo->query('SELECT COUNT(*) FROM fiado_combos WHERE fiado_id = ' . $firstId)->fetchColumn() !== 1) {
            throw new RuntimeException('La combinación debe conservar todas las líneas de productos y combos.');
        }
        $mergedPayments = $pdo->query('SELECT id, fiado_id, amount, currency, exchange_rate, paid_at FROM fiado_payments ORDER BY id')->fetchAll();
        if (count($mergedPayments) !== count($paymentRows)) {
            throw new RuntimeException('La combinación no debe perder ni duplicar pagos.');
        }
        foreach ($mergedPayments as $index => $payment) {
            $expected = $paymentRows[$index];
            if ((int)$payment['id'] !== (int)$expected['id'] || (int)$payment['fiado_id'] !== $firstId
                || (float)$payment['amount'] !== (float)$expected['amount'] || $payment['currency'] !== $expected['currency']
                || (float)$payment['exchange_rate'] !== (float)$expected['exchange_rate'] || $payment['paid_at'] !== $expected['paid_at']) {
                throw new RuntimeException('Los pagos combinados deben conservar sus importes, tasas, fechas e identificadores.');
            }
        }
        $mergedComboItems = $pdo->query('SELECT id, fiado_id, combo_name, quantity, combo_fiado_price_usd FROM fiado_combos')->fetchAll();
        if (count($mergedComboItems) !== count($comboItems) || (int)$mergedComboItems[0]['fiado_id'] !== $firstId
            || (int)$mergedComboItems[0]['id'] !== (int)$comboItems[0]['id']
            || $mergedComboItems[0]['combo_name'] !== $comboItems[0]['combo_name']
            || (float)$mergedComboItems[0]['quantity'] !== (float)$comboItems[0]['quantity']
            || (float)$mergedComboItems[0]['combo_fiado_price_usd'] !== (float)$comboItems[0]['combo_fiado_price_usd']
            || $pdo->query('SELECT fiado_combo_item_id, product_name, quantity FROM fiado_combo_products')->fetchAll() !== $comboSnapshot) {
            throw new RuntimeException('La combinación debe preservar la línea y la instantánea de componentes del combo.');
        }
        $merged = array_values(array_filter(
            dashboardData($pdo)['fiados'],
            static fn(array $fiado): bool => (int)$fiado['id'] === $firstId
        ))[0] ?? null;
        if (!$merged || count($merged['items']) !== 3 || abs((float)$merged['total_usd'] - 10) > 0.0001
            || abs((float)$merged['paid_usd'] - 2.5) > 0.0001 || abs((float)$merged['balance_usd'] - 7.5) > 0.0001) {
            throw new RuntimeException('El saldo del fiado combinado debe sumar correctamente productos, combos y pagos.');
        }

        foreach ([$differentDateId, $differentClientId] as $unmatchedId) {
            try {
                combineFiados($pdo, ['id' => $unmatchedId]);
                throw new RuntimeException('No deben combinarse fiados de fechas o clientes distintos.');
            } catch (ApiException $error) {
                if ($error->status !== 409) {
                    throw $error;
                }
            }
        }

        fwrite(STDOUT, "fiado-combine-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';