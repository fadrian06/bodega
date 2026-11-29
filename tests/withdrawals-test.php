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
        $tableExists = $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'stock_withdrawals'")->fetchColumn();
        if ($tableExists === false) {
            throw new RuntimeException('Debe existir una tabla para registrar retiros de inventario.');
        }

        $columns = array_column($pdo->query('PRAGMA table_info(stock_withdrawals)')->fetchAll(), 'name');
        foreach (['id', 'product_name', 'date', 'quantity', 'reason'] as $column) {
            if (!in_array($column, $columns, true)) {
                throw new RuntimeException("Falta la columna {$column} en el historial de retiros.");
            }
        }

        $productName = saveEntity($pdo, 'product', [
            'name' => 'Arroz para retiros',
            'sale_price_usd' => '2,00',
            'fiado_price_usd' => '1,75',
            'initial_stock' => '10',
        ]);
        $personalWithdrawalId = saveEntity($pdo, 'withdrawal', [
            'product_name' => $productName,
            'withdrawal_date' => '2026-11-29',
            'quantity' => '3,5',
            'reason' => 'personal',
        ]);
        if (!is_int($personalWithdrawalId) || abs(availableProductStock($pdo, $productName) - 6.5) > 0.0001) {
            throw new RuntimeException('El retiro por consumo debe descontarse del inventario.');
        }

        $giftWithdrawalId = saveEntity($pdo, 'withdrawal', [
            'product_name' => $productName,
            'withdrawal_date' => '2026-11-29',
            'quantity' => '1,5',
            'reason' => 'gift',
        ]);
        if (abs(availableProductStock($pdo, $productName) - 5) > 0.0001) {
            throw new RuntimeException('Los regalos también deben descontarse del inventario.');
        }

        $assertRejected = static function (callable $operation, string $message): void {
            try {
                $operation();
                throw new RuntimeException($message);
            } catch (ApiException) {
            }
        };
        $assertRejected(static fn() => saveEntity($pdo, 'withdrawal', [
            'product_name' => $productName,
            'withdrawal_date' => '2026-11-29',
            'quantity' => '5,1',
            'reason' => 'personal',
        ]), 'No debe permitir retirar más unidades que las disponibles.');
        $assertRejected(static fn() => saveEntity($pdo, 'withdrawal', [
            'product_name' => $productName,
            'withdrawal_date' => '2026-11-29',
            'quantity' => '1',
            'reason' => 'venta',
        ]), 'Solo deben aceptarse los motivos Consumo o Regalo.');
        $assertRejected(static fn() => saveEntity($pdo, 'withdrawal', [
            'id' => $personalWithdrawalId,
            'product_name' => $productName,
            'withdrawal_date' => '2026-11-29',
            'quantity' => '8,6',
            'reason' => 'personal',
        ]), 'No debe permitir editar un retiro para dejar el inventario negativo.');
        if (abs(availableProductStock($pdo, $productName) - 5) > 0.0001) {
            throw new RuntimeException('Una edición rechazada debe revertirse sin cambiar el inventario.');
        }

        saveEntity($pdo, 'withdrawal', [
            'id' => $personalWithdrawalId,
            'product_name' => $productName,
            'withdrawal_date' => '2026-11-28',
            'quantity' => '2,5',
            'reason' => 'gift',
        ]);
        $withdrawals = dashboardData($pdo)['withdrawals'];
        if (count($withdrawals) !== 2 || $withdrawals[1]['reason'] !== 'gift'
            || $withdrawals[1]['product_name'] !== $productName || $withdrawals[1]['quantity'] != 2.5
            || $withdrawals[1]['withdrawal_date'] !== '2026-11-28') {
            throw new RuntimeException('El historial debe mostrar producto, fecha, cantidad y motivo del retiro.');
        }

        $product = array_values(array_filter(
            dashboardData($pdo)['products'],
            static fn(array $item): bool => $item['name'] === $productName
        ))[0] ?? null;
        if (!$product || (int)$product['can_delete'] !== 0 || abs((float)$product['stock'] - 6) > 0.0001) {
            throw new RuntimeException('El inventario y la protección del producto deben incluir retiros.');
        }
        $assertRejected(static fn() => deleteEntity($pdo, 'product', $productName), 'No debe eliminarse un producto con retiros asociados.');

        $renamedProduct = saveEntity($pdo, 'product', [
            'original_name' => $productName,
            'name' => 'Arroz retirado',
            'sale_price_usd' => '2,00',
            'fiado_price_usd' => '1,75',
        ]);
        if ($renamedProduct !== 'Arroz retirado'
            || (int)$pdo->query("SELECT COUNT(*) FROM stock_withdrawals WHERE product_name = 'Arroz retirado'")->fetchColumn() !== 2) {
            throw new RuntimeException('Renombrar el producto debe conservar las referencias de los retiros.');
        }

        deleteEntity($pdo, 'withdrawal', $giftWithdrawalId);
        if (abs(availableProductStock($pdo, $renamedProduct) - 7.5) > 0.0001) {
            throw new RuntimeException('Eliminar un retiro debe restaurar la cantidad al inventario.');
        }
        deleteEntity($pdo, 'withdrawal', $personalWithdrawalId);
        if (abs(availableProductStock($pdo, $renamedProduct) - 10) > 0.0001
            || dashboardData($pdo)['withdrawals'] !== []) {
            throw new RuntimeException('Al borrar todos los retiros, se debe restaurar el inventario y vaciar el historial.');
        }

        fwrite(STDOUT, "withdrawals-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';