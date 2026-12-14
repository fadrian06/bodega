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
        if (!function_exists('productStockMovements')) {
            throw new RuntimeException('Debe existir un historial de movimientos de cantidad por producto.');
        }

        $pdo = db();
        $productName = 'Producto historial';
        $comboName = 'Combo historial';
        $email = 'product-movements-test@gmail.com';
        $assertNear = static function (float $actual, float $expected, string $field): void {
            if (abs($actual - $expected) > 0.0001) {
                throw new RuntimeException("{$field}: esperado {$expected}, recibido {$actual}.");
            }
        };

        $pdo->prepare("INSERT INTO users(email, role_name) VALUES (?, 'Administrador')")->execute([$email]);
        $_SESSION['user_email'] = $email;
        $pdo->prepare('INSERT INTO products(code, name, sale_price_usd, fiado_price_usd, initial_stock) VALUES (?, ?, 2, 1.5, 10)')
            ->execute(['MOV-HISTORY-1', $productName]);
        $pdo->prepare('INSERT INTO products(code, name) VALUES (?, ?)')
            ->execute(['MOV-HISTORY-2', 'Producto elaborado']);
        $pdo->prepare('INSERT INTO suppliers(rif, name) VALUES (?, ?)')->execute(['J-MOV-HISTORY', 'Proveedor historial']);
        $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute(['Cliente historial']);
        $pdo->prepare('INSERT INTO combos(name, sale_price_usd, fiado_price_usd) VALUES (?, 4, 3)')->execute([$comboName]);
        $pdo->prepare('INSERT INTO combo_products(combo_name, product_name, quantity) VALUES (?, ?, 2)')->execute([$comboName, $productName]);

        $pdo->prepare("INSERT INTO purchases(id, supplier_rif, date, time, exchange_rate, customer_name) VALUES ('FAC-MOV-1', 'J-MOV-HISTORY', '2026-01-02', '08:00', 1, 'Bodega')")->execute();
        $pdo->prepare('INSERT INTO purchase_combos(purchase_id, combo_name, quantity, subtotal, currency) VALUES (?, ?, 1, 4, ?)')
            ->execute(['FAC-MOV-1', $comboName, 'USD']);
        $purchaseComboId = (int)$pdo->lastInsertId();
        $purchaseItem = $pdo->prepare('INSERT INTO purchase_products(purchase_id, product_name, quantity, subtotal, currency, purchase_combo_id) VALUES (?, ?, ?, ?, ?, ?)');
        $purchaseItem->execute(['FAC-MOV-1', $productName, 5, 5, 'USD', null]);
        $purchaseItem->execute(['FAC-MOV-1', $productName, 2, 4, 'USD', $purchaseComboId]);

        $pdo->prepare('INSERT INTO productions(product_name, date, quantity) VALUES (?, ?, ?)')
            ->execute([$productName, '2026-01-03', 4]);
        $pdo->prepare('INSERT INTO productions(product_name, date, quantity) VALUES (?, ?, ?)')
            ->execute(['Producto elaborado', '2026-01-04', 1]);
        $inputProductionId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO production_inputs(production_id, product_name, quantity) VALUES (?, ?, 1)')
            ->execute([$inputProductionId, $productName]);

        $pdo->prepare('INSERT INTO fiados(client_nickname, date) VALUES (?, ?)')->execute(['Cliente historial', '2026-01-05']);
        $fiadoId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO fiado_products(fiado_id, product_name, quantity, product_fiado_price_usd) VALUES (?, ?, 2, 1.5)')
            ->execute([$fiadoId, $productName]);
        $pdo->prepare('INSERT INTO fiados(client_nickname, date) VALUES (?, ?)')->execute(['Cliente historial', '2026-01-06']);
        $comboFiadoId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO fiado_combos(fiado_id, combo_name, quantity, combo_fiado_price_usd) VALUES (?, ?, 2, 3)')
            ->execute([$comboFiadoId, $comboName]);
        $fiadoComboItemId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO fiado_combo_products(fiado_combo_item_id, product_name, quantity) VALUES (?, ?, 2)')
            ->execute([$fiadoComboItemId, $productName]);

        $pdo->prepare("INSERT INTO withdrawals(date, reason, user_email) VALUES ('2026-01-07', 'damaged', ?)")
            ->execute([$email]);
        $productWithdrawalId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO withdrawal_products(withdrawal_id, product_name, quantity, sale_price_usd) VALUES (?, ?, 1, 2)')
            ->execute([$productWithdrawalId, $productName]);
        $pdo->prepare("INSERT INTO withdrawals(date, reason, user_email) VALUES ('2026-01-08', 'gift', ?)")
            ->execute([$email]);
        $comboWithdrawalId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO withdrawal_combos(withdrawal_id, combo_name, quantity, sale_price_usd) VALUES (?, ?, 1, 4)')
            ->execute([$comboWithdrawalId, $comboName]);
        $withdrawalComboId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO withdrawal_combo_products(withdrawal_combo_id, product_name, quantity) VALUES (?, ?, 2)')
            ->execute([$withdrawalComboId, $productName]);

        $pdo->prepare('INSERT INTO sales(date, client_nickname) VALUES (?, ?)')->execute(['2026-01-09', 'Cliente historial']);
        $saleId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO sale_products(sale_id, product_name, quantity, unit_price_usd) VALUES (?, ?, 3, 2)')
            ->execute([$saleId, $productName]);
        $pdo->prepare('INSERT INTO sale_combos(sale_id, combo_name, quantity, unit_price_usd) VALUES (?, ?, 2, 4)')
            ->execute([$saleId, $comboName]);
        $saleComboId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO sale_combo_products(sale_combo_id, product_name, quantity) VALUES (?, ?, 2)')
            ->execute([$saleComboId, $productName]);

        $history = productStockMovements($pdo, $productName);
        $types = array_count_values(array_column($history['movements'], 'type'));
        $expectedTypes = [
            'opening' => 1,
            'purchase' => 2,
            'production' => 1,
            'production_input' => 1,
            'fiado' => 1,
            'fiado_combo' => 1,
            'withdrawal' => 1,
            'withdrawal_combo' => 1,
            'sale' => 1,
            'sale_combo' => 1,
        ];
        if ($types !== $expectedTypes) {
            throw new RuntimeException('El historial debe incluir movimientos directos y componentes históricos de combos.');
        }
        $assertNear((float)$history['stock'], 4, 'Cantidad disponible devuelta por el historial');
        $assertNear((float)$history['movements'][array_key_last($history['movements'])]['balance_after'], availableProductStock($pdo, $productName), 'Saldo final del historial');
        if (array_column($history['movements'], 'date') !== [null, '2026-01-02', '2026-01-02', '2026-01-03', '2026-01-04', '2026-01-05', '2026-01-06', '2026-01-07', '2026-01-08', '2026-01-09', '2026-01-09']) {
            throw new RuntimeException('Los movimientos deben ordenarse por fecha y mostrar la cantidad inicial antes del historial fechado.');
        }
        $purchaseLabels = array_column(array_filter($history['movements'], static fn(array $movement): bool => $movement['type'] === 'purchase'), 'label');
        $fiadoLabels = array_column(array_filter($history['movements'], static fn(array $movement): bool => in_array($movement['type'], ['fiado', 'fiado_combo'], true)), 'label');
        if ($purchaseLabels !== ['Compra a Proveedor historial', 'Compra a Proveedor historial']) {
            throw new RuntimeException('Las compras deben mostrar el proveedor en lugar del ID de la compra.');
        }
        if ($fiadoLabels !== ['Fiado de Cliente historial', 'Fiado de combo «Combo historial» para Cliente historial']) {
            throw new RuntimeException('Los fiados deben mostrar el cliente en lugar del ID del fiado.');
        }

        fwrite(STDOUT, "product-movements-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';