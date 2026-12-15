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
        $tableNames = array_map('strval', $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN));
        foreach (['withdrawals', 'withdrawal_combos', 'withdrawal_combo_products', 'withdrawal_products'] as $table) {
            if (!in_array($table, $tableNames, true)) {
                throw new RuntimeException("Falta la tabla {$table} en el esquema de retiros.");
            }
        }
        foreach (['stock_withdrawals', 'stock_combo_withdrawals', 'stock_combo_withdrawal_products'] as $table) {
            if (in_array($table, $tableNames, true)) {
                throw new RuntimeException("La inicialización no debe crear la tabla antigua {$table}.");
            }
        }

        $withdrawalColumns = array_column($pdo->query('PRAGMA table_info(withdrawals)')->fetchAll(), 'name');
        foreach (['id', 'date', 'reason', 'user_email'] as $column) {
            if (!in_array($column, $withdrawalColumns, true)) {
                throw new RuntimeException("Falta la columna {$column} en withdrawals.");
            }
        }
        $productColumns = array_column($pdo->query('PRAGMA table_info(withdrawal_products)')->fetchAll(), 'name');
        foreach (['id', 'withdrawal_id', 'product_name', 'quantity', 'sale_price_usd'] as $column) {
            if (!in_array($column, $productColumns, true)) {
                throw new RuntimeException("Falta la columna {$column} en withdrawal_products.");
            }
        }
        $comboColumns = array_column($pdo->query('PRAGMA table_info(withdrawal_combos)')->fetchAll(), 'name');
        foreach (['id', 'withdrawal_id', 'combo_name', 'quantity', 'sale_price_usd'] as $column) {
            if (!in_array($column, $comboColumns, true)) {
                throw new RuntimeException("Falta la columna {$column} en withdrawal_combos.");
            }
        }
        $userForeignKey = array_filter(
            $pdo->query('PRAGMA foreign_key_list(withdrawals)')->fetchAll(),
            static fn(array $foreignKey): bool => $foreignKey['table'] === 'users'
                && $foreignKey['from'] === 'user_email'
                && $foreignKey['to'] === 'email'
                && strtoupper($foreignKey['on_update']) === 'CASCADE'
                && strtoupper($foreignKey['on_delete']) === 'RESTRICT'
        );
        if ($userForeignKey === []) {
            throw new RuntimeException('El correo del usuario del retiro debe tener una clave foránea a users.email.');
        }


        $pdo->prepare('INSERT INTO users(email) VALUES (?)')->execute(['retirador@gmail.com']);
        $pdo->prepare('INSERT INTO users(email) VALUES (?)')->execute(['editor@gmail.com']);
        $_SESSION['user_email'] = 'retirador@gmail.com';

        $productName = saveEntity($pdo, 'product', [
            'name' => 'Arroz para retiros',
            'sale_price_usd' => '2,00',
            'fiado_price_usd' => '1,75',
            'initial_stock' => '10',
            'unit' => 'kg',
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
        if ($pdo->query('SELECT user_email FROM withdrawals WHERE id = ' . $personalWithdrawalId)->fetchColumn() !== 'retirador@gmail.com') {
            throw new RuntimeException('Cada retiro nuevo debe guardar el correo del usuario que lo registra.');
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

        $_SESSION['user_email'] = 'editor@gmail.com';
        saveEntity($pdo, 'withdrawal', [
            'id' => $personalWithdrawalId,
            'product_name' => $productName,
            'withdrawal_date' => '2026-11-28',
            'quantity' => '2,5',
            'reason' => 'gift',
        ]);
        if ($pdo->query('SELECT user_email FROM withdrawals WHERE id = ' . $personalWithdrawalId)->fetchColumn() !== 'retirador@gmail.com') {
            throw new RuntimeException('Editar un retiro no debe reemplazar el usuario que lo registró.');
        }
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
            'unit' => 'kg',
        ]);
        if ($renamedProduct !== 'Arroz retirado'
            || (int)$pdo->query("SELECT COUNT(*) FROM withdrawal_products WHERE product_name = " . $pdo->quote($renamedProduct))->fetchColumn() !== 2) {
            throw new RuntimeException('Renombrar el producto debe actualizar las referencias de los retiros.');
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
        $lossWithdrawalId = saveEntity($pdo, 'withdrawal', [
            'product_name' => $renamedProduct,
            'withdrawal_date' => '2026-11-29',
            'quantity' => '1',
            'reason' => 'lost',
        ]);
        $lossWithdrawal = dashboardData($pdo)['withdrawals'][0] ?? null;
        if (!$lossWithdrawal || $lossWithdrawal['id'] !== $lossWithdrawalId || $lossWithdrawal['reason'] !== 'lost'
            || abs(availableProductStock($pdo, $renamedProduct) - 9) > 0.0001) {
            throw new RuntimeException('El motivo Extravío debe guardarse y descontar el producto del inventario.');
        }
        deleteEntity($pdo, 'withdrawal', $lossWithdrawalId);
        $damagedWithdrawalId = saveEntity($pdo, 'withdrawal', [
            'product_name' => $renamedProduct,
            'withdrawal_date' => '2026-11-29',
            'quantity' => '1',
            'reason' => 'damaged',
        ]);
        $damagedWithdrawal = dashboardData($pdo)['withdrawals'][0] ?? null;
        if (!$damagedWithdrawal || $damagedWithdrawal['id'] !== $damagedWithdrawalId || $damagedWithdrawal['reason'] !== 'damaged'
            || abs(availableProductStock($pdo, $renamedProduct) - 9) > 0.0001) {
            throw new RuntimeException('El motivo Dañado debe guardarse y descontar el producto del inventario.');
        }
        deleteEntity($pdo, 'withdrawal', $damagedWithdrawalId);

        $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)')->execute(['Proveedor de retiros', 'J-WITHDRAWAL-COST']);
        $comboProductName = saveEntity($pdo, 'product', [
            'name' => 'Producto componente retirado',
            'sale_price_usd' => '3',
            'fiado_price_usd' => '3',
        ]);
        savePurchase($pdo, [
            'id' => 'WITHDRAWAL-COST-PURCHASE',
            'supplier_id' => 'J-WITHDRAWAL-COST',
            'purchase_date' => '2026-11-30',
            'purchase_time' => '08:00',
            'exchange_rate' => '100',
            'items' => [
                ['description' => 'Arroz retirado', 'sale_price_usd' => '2', 'fiado_price_usd' => '1.75', 'quantity' => '4', 'subtotal' => '20', 'currency' => 'USD'],
                ['description' => 'Producto componente retirado', 'sale_price_usd' => '3', 'fiado_price_usd' => '3', 'quantity' => '4', 'subtotal' => '12', 'currency' => 'USD'],
            ],
        ]);
        saveEntity($pdo, 'combo', [
            'name' => 'Combo retirado con costo',
            'sale_price_usd' => '10',
            'fiado_price_usd' => '10',
            'items' => [
                ['product_name' => $renamedProduct, 'quantity' => '2'],
                ['product_name' => $comboProductName, 'quantity' => '1'],
            ],
        ]);
        saveEntity($pdo, 'withdrawal', [
            'product_name' => $renamedProduct,
            'withdrawal_date' => '2026-11-30',
            'quantity' => '1',
            'reason' => 'personal',
        ]);
        saveEntity($pdo, 'withdrawal', [
            'item_type' => 'combo',
            'combo_name' => 'Combo retirado con costo',
            'withdrawal_date' => '2026-11-30',
            'quantity' => '1',
            'reason' => 'lost',
        ]);
        $damagedComboWithdrawalId = saveEntity($pdo, 'withdrawal', [
            'item_type' => 'combo',
            'combo_name' => 'Combo retirado con costo',
            'withdrawal_date' => '2026-11-30',
            'quantity' => '1',
            'reason' => 'damaged',
        ]);
        $multiComboWithdrawalId = saveEntity($pdo, 'withdrawal', [
            'item_type' => 'combo',
            'combo_name' => 'Combo retirado con costo',
            'withdrawal_date' => '2026-11-30',
            'quantity' => '2',
            'reason' => 'personal',
        ]);
        $multiComboSnapshot = $pdo->query(<<<SQL
            SELECT snapshot.product_name, snapshot.quantity
            FROM withdrawal_combos item
            JOIN withdrawal_combo_products snapshot ON snapshot.withdrawal_combo_id = item.id
            WHERE item.withdrawal_id = {$multiComboWithdrawalId}
            SQL)->fetchAll();
        $multiComboQuantities = array_column($multiComboSnapshot, 'quantity', 'product_name');
        if (count($multiComboQuantities) !== 2
            || (float)($multiComboQuantities[$renamedProduct] ?? 0) !== 2.0
            || (float)($multiComboQuantities[$comboProductName] ?? 0) !== 1.0
            || abs(availableProductStock($pdo, $renamedProduct) - 5) > 0.0001
            || abs(availableProductStock($pdo, $comboProductName)) > 0.0001) {
            throw new RuntimeException('Un retiro de varias unidades debe guardar componentes por combo y descontar la cantidad total una sola vez.');
        }
        deleteEntity($pdo, 'withdrawal', $multiComboWithdrawalId);
        if (abs(availableProductStock($pdo, $renamedProduct) - 9) > 0.0001
            || abs(availableProductStock($pdo, $comboProductName) - 2) > 0.0001) {
            throw new RuntimeException('Eliminar un retiro de varias unidades debe restaurar todos los componentes del combo.');
        }
        $openingOnlyProduct = saveEntity($pdo, 'product', [
            'name' => 'Producto retirado sin costo conocido',
            'sale_price_usd' => '3',
            'fiado_price_usd' => '3',
            'initial_stock' => '2',
        ]);
        saveEntity($pdo, 'withdrawal', [
            'product_name' => $openingOnlyProduct,
            'withdrawal_date' => '2026-11-30',
            'quantity' => '1',
            'reason' => 'personal',
        ]);

        $costedWithdrawals = dashboardData($pdo)['withdrawals'];
        $directCost = array_values(array_filter($costedWithdrawals, static fn(array $item): bool => $item['item_type'] === 'product' && $item['product_name'] === $renamedProduct))[0] ?? null;
        $comboCost = array_values(array_filter($costedWithdrawals, static fn(array $item): bool => $item['item_type'] === 'combo' && $item['product_name'] === 'Combo retirado con costo' && $item['reason'] === 'lost'))[0] ?? null;
        $unknownCost = array_values(array_filter($costedWithdrawals, static fn(array $item): bool => $item['product_name'] === $openingOnlyProduct))[0] ?? null;
        if (!$directCost || abs((float)($directCost['withdrawal_value_usd'] ?? 0) - 2) > 0.0001 || (int)($directCost['value_complete'] ?? 0) !== 1
            || abs((float)$pdo->query('SELECT sale_price_usd FROM withdrawal_products WHERE withdrawal_id = ' . (int)$directCost['id'])->fetchColumn() - 2) > 0.0001) {
            throw new RuntimeException('El valor de un retiro de producto debe usar y guardar el precio de venta vigente al anotarlo.');
        }
        if (!$comboCost || $comboCost['reason'] !== 'lost' || abs((float)($comboCost['withdrawal_value_usd'] ?? 0) - 10) > 0.0001 || (int)($comboCost['value_complete'] ?? 0) !== 1
            || abs((float)$pdo->query('SELECT sale_price_usd FROM withdrawal_combos WHERE withdrawal_id = ' . (int)$comboCost['id'])->fetchColumn() - 10) > 0.0001) {
            throw new RuntimeException('El valor de un retiro de combo debe usar y guardar el precio histórico del combo, no los costos de sus componentes.');
        }
        $damagedComboWithdrawal = array_values(array_filter($costedWithdrawals, static fn(array $item): bool => $item['id'] === $damagedComboWithdrawalId && $item['item_type'] === 'combo'))[0] ?? null;
        if (!$damagedComboWithdrawal || $damagedComboWithdrawal['reason'] !== 'damaged') {
            throw new RuntimeException('El motivo Dañado debe guardarse en los retiros de combos.');
        }
        if (!$unknownCost || abs((float)($unknownCost['withdrawal_value_usd'] ?? 0) - 3) > 0.0001 || (int)($unknownCost['value_complete'] ?? 0) !== 1) {
            throw new RuntimeException('Un retiro de inventario inicial debe valorarse con el precio de venta histórico, aunque no existan compras.');
        }
        $pdo->exec('UPDATE products SET sale_price_usd = 99 WHERE name = ' . $pdo->quote($renamedProduct));
        $pdo->exec("UPDATE combos SET sale_price_usd = 99 WHERE name = 'Combo retirado con costo'");
        saveEntity($pdo, 'withdrawal', [
            'id' => $directCost['id'],
            'product_name' => $renamedProduct,
            'withdrawal_date' => '2026-11-30',
            'quantity' => '1',
            'reason' => 'personal',
        ]);
        saveEntity($pdo, 'withdrawal', [
            'id' => $comboCost['id'],
            'item_type' => 'combo',
            'combo_name' => 'Combo retirado con costo',
            'withdrawal_date' => '2026-11-30',
            'quantity' => '1',
            'reason' => 'gift',
        ]);
        $updatedWithdrawals = dashboardData($pdo)['withdrawals'];
        $updatedDirectCost = array_values(array_filter($updatedWithdrawals, static fn(array $item): bool => $item['id'] === $directCost['id'] && $item['item_type'] === 'product'))[0] ?? null;
        $updatedComboCost = array_values(array_filter($updatedWithdrawals, static fn(array $item): bool => $item['id'] === $comboCost['id'] && $item['item_type'] === 'combo'))[0] ?? null;
        if (!$updatedDirectCost || abs((float)$updatedDirectCost['withdrawal_value_usd'] - 2) > 0.0001
            || !$updatedComboCost || abs((float)$updatedComboCost['withdrawal_value_usd'] - 10) > 0.0001) {
            throw new RuntimeException('Cambiar los precios actuales del catálogo no debe alterar el valor histórico de retiros guardado.');
        }

        fwrite(STDOUT, "withdrawals-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';