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
        $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute(['Ana']);
        $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute(['Beto']);
        $pdo->prepare('INSERT INTO products(code, name, official_name, fiado_price_usd, sale_price_usd) VALUES (?, ?, ?, ?, ?)')
            ->execute(['REPORT-PRODUCT', 'Producto informe', 'Producto informe', 5, 5]);
        $pdo->prepare('INSERT INTO combos(name, fiado_price_usd) VALUES (?, ?)')->execute(['Combo informe', 5]);

        $insertFiado = static function (string $client, string $date, array $items, array $payments = [], ?array $combo = null) use ($pdo): int {
            $pdo->prepare('INSERT INTO fiados(client_nickname, date) VALUES (?, ?)')->execute([$client, $date]);
            $fiadoId = (int)$pdo->lastInsertId();
            $insertItem = $pdo->prepare('INSERT INTO fiado_products(fiado_id, product_name, quantity, product_fiado_price_usd) VALUES (?, ?, ?, ?)');
            foreach ($items as $item) {
                $insertItem->execute([$fiadoId, 'Producto informe', $item[0], $item[1]]);
            }
            if ($combo !== null) {
                $pdo->prepare('INSERT INTO fiado_combo_items(fiado_id, combo_name, quantity, combo_fiado_price_usd) VALUES (?, ?, ?, ?)')
                    ->execute([$fiadoId, 'Combo informe', $combo[0], $combo[1]]);
            }
            $insertPayment = $pdo->prepare('INSERT INTO fiado_payments(fiado_id, amount, currency, exchange_rate) VALUES (?, ?, ?, ?)');
            foreach ($payments as $payment) {
                $insertPayment->execute([$fiadoId, $payment[0], $payment[1], $payment[2]]);
            }
            return $fiadoId;
        };

        $firstAnaFiado = $insertFiado('Ana', '2026-03-01', [[2, 5]], [], [1, 5]);
        $secondAnaFiado = $insertFiado('Ana', '2026-03-31', [[1, 4]]);
        $paidBetoFiado = $insertFiado('Beto', '2026-03-15', [[2, 5]], [[10, 'USD', 1]]);
        $openBetoFiado = $insertFiado('Beto', '2026-03-20', [[1, 7]]);
        $outsideBetoFiado = $insertFiado('Beto', '2026-02-28', [[1, 8]]);
        $insertFiado('Ana', '2026-03-01', [[1, 10]], [[100, 'BS', 50]]);

        $report = fiadoReceivablesReport($pdo, ['from_date' => '2026-03-01', 'to_date' => '2026-03-31']);
        if ($report['from_date'] !== '2026-03-01' || $report['to_date'] !== '2026-03-31'
            || $report['client_count'] !== 2 || $report['fiado_count'] !== 4
            || abs($report['balance_usd'] - 34) > 0.0001) {
            throw new RuntimeException('El listado debe incluir los extremos del rango, agrupar cuentas abiertas y sumar correctamente los saldos.');
        }
        $clients = array_column($report['clients'], null, 'client_id');
        if (count($clients['Ana']['fiados']) !== 3 || abs($clients['Ana']['balance_usd'] - 27) > 0.0001
            || !in_array($firstAnaFiado, array_column($clients['Ana']['fiados'], 'id'), true)
            || !in_array($secondAnaFiado, array_column($clients['Ana']['fiados'], 'id'), true)
            || !in_array($openBetoFiado, array_column($clients['Beto']['fiados'], 'id'), true)
            || in_array($paidBetoFiado, array_column($clients['Beto']['fiados'], 'id'), true)
            || in_array($outsideBetoFiado, array_column($clients['Beto']['fiados'], 'id'), true)
            || abs($clients['Beto']['balance_usd'] - 7) > 0.0001) {
            throw new RuntimeException('El informe debe omitir fiados pagados o fuera de fecha y agrupar por cliente.');
        }
        $bolivarFiado = $insertFiado('Ana', '2026-03-10', [[1, 10]], [[100, 'BS', 50]]);
        $reportAfterBolivarPayment = fiadoReceivablesReport($pdo, ['from_date' => '2026-03-10', 'to_date' => '2026-03-10']);
        if ($reportAfterBolivarPayment['fiado_count'] !== 1
            || (int)$reportAfterBolivarPayment['clients'][0]['fiados'][0]['id'] !== $bolivarFiado
            || abs($reportAfterBolivarPayment['balance_usd'] - 8) > 0.0001) {
            throw new RuntimeException('Los abonos en bolívares deben restarse usando la tasa guardada en cada pago.');
        }

        foreach ([['2026-03-32', '2026-03-31'], ['2026-04-01', '2026-03-31']] as [$from, $to]) {
            try {
                fiadoReceivablesReport($pdo, ['from_date' => $from, 'to_date' => $to]);
                throw new RuntimeException('El informe debe rechazar fechas inválidas y rangos invertidos.');
            } catch (ApiException) {
            }
        }

        fwrite(STDOUT, "fiado-report-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';