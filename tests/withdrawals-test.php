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
        foreach (['id', 'product_name', 'date', 'quantity', 'reason', 'user_email', 'sale_price_usd'] as $column) {
            if (!in_array($column, $columns, true)) {
                throw new RuntimeException("Falta la columna {$column} en el historial de retiros.");
            }
        }
        $comboColumns = array_column($pdo->query('PRAGMA table_info(stock_combo_withdrawals)')->fetchAll(), 'name');
        if (!in_array('sale_price_usd', $comboColumns, true)) {
            throw new RuntimeException('Falta el precio de venta histórico en el historial de retiros de combos.');
        }
        $userForeignKey = array_filter(
            $pdo->query('PRAGMA foreign_key_list(stock_withdrawals)')->fetchAll(),
            static fn(array $foreignKey): bool => $foreignKey['table'] === 'users'
                && $foreignKey['from'] === 'user_email'
                && $foreignKey['to'] === 'email'
                && strtoupper($foreignKey['on_update']) === 'CASCADE'
                && strtoupper($foreignKey['on_delete']) === 'RESTRICT'
        );
        if ($userForeignKey === []) {
            throw new RuntimeException('El correo del usuario del retiro debe tener una clave foránea a users.email.');
        }

        $legacyPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $legacyPdo->exec(<<<'SQL'
            PRAGMA foreign_keys = ON;
            CREATE TABLE users (email TEXT PRIMARY KEY COLLATE NOCASE NOT NULL);
            CREATE TABLE stock_withdrawals (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                product_name TEXT NOT NULL,
                date TEXT NOT NULL,
                quantity REAL NOT NULL,
                reason TEXT NOT NULL
            );
            INSERT INTO stock_withdrawals(product_name, date, quantity, reason)
            VALUES ('Producto anterior', '2026-11-29', 1, 'personal');
            SQL);
        ensureStockWithdrawalUserEmailColumn($legacyPdo);
        ensureStockWithdrawalUserEmailColumn($legacyPdo);
        $legacyWithdrawal = $legacyPdo->query('SELECT id, user_email FROM stock_withdrawals')->fetch();
        $legacyForeignKeys = $legacyPdo->query('PRAGMA foreign_key_list(stock_withdrawals)')->fetchAll();
        if (!$legacyWithdrawal || $legacyWithdrawal['user_email'] !== null
            || !array_filter($legacyForeignKeys, static fn(array $foreignKey): bool => $foreignKey['table'] === 'users'
                && $foreignKey['from'] === 'user_email' && $foreignKey['to'] === 'email')) {
            throw new RuntimeException('La migración debe preservar los retiros existentes y añadir la FK de forma idempotente.');
        }

        $legacyPricesPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $legacyPricesPdo->exec(<<<'SQL'
            CREATE TABLE stock_withdrawals (id INTEGER PRIMARY KEY, product_name TEXT NOT NULL, date TEXT NOT NULL, quantity REAL NOT NULL, reason TEXT NOT NULL);
            CREATE TABLE stock_combo_withdrawals (id INTEGER PRIMARY KEY, combo_name TEXT NOT NULL, date TEXT NOT NULL, quantity REAL NOT NULL, reason TEXT NOT NULL, user_email TEXT NOT NULL);
            INSERT INTO stock_withdrawals VALUES (1, 'Producto antiguo', '2026-11-29', 1, 'personal');
            INSERT INTO stock_combo_withdrawals VALUES (1, 'Combo antiguo', '2026-11-29', 1, 'gift', 'retirador@gmail.com');
            SQL);
        ensureWithdrawalSalePriceColumns($legacyPricesPdo);
        ensureWithdrawalSalePriceColumns($legacyPricesPdo);
        if ($legacyPricesPdo->query('SELECT sale_price_usd FROM stock_withdrawals WHERE id = 1')->fetchColumn() !== null
            || $legacyPricesPdo->query('SELECT sale_price_usd FROM stock_combo_withdrawals WHERE id = 1')->fetchColumn() !== null) {
            throw new RuntimeException('La migración debe preservar los retiros históricos sin inventar sus precios de venta.');
        }

        $legacyReasonsPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $legacyReasonsPdo->exec(<<<'SQL'
            PRAGMA foreign_keys = ON;
            CREATE TABLE users (email TEXT PRIMARY KEY);
            CREATE TABLE products (name TEXT PRIMARY KEY);
            CREATE TABLE combos (name TEXT PRIMARY KEY);
            CREATE TABLE stock_withdrawals (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                product_name TEXT NOT NULL REFERENCES products(name),
                date TEXT NOT NULL,
                quantity REAL NOT NULL,
                sale_price_usd REAL NULL,
                reason TEXT NOT NULL CHECK(reason IN ('personal', 'gift', 'lost')),
                user_email TEXT REFERENCES users(email)
            );
            CREATE TABLE stock_combo_withdrawals (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                combo_name TEXT NOT NULL REFERENCES combos(name),
                date TEXT NOT NULL,
                quantity REAL NOT NULL,
                sale_price_usd REAL NULL,
                reason TEXT NOT NULL CHECK(reason IN ('personal', 'gift', 'lost')),
                user_email TEXT NOT NULL REFERENCES users(email)
            );
            CREATE TABLE stock_combo_withdrawal_products (
                withdrawal_id INTEGER NOT NULL REFERENCES stock_combo_withdrawals(id) ON DELETE CASCADE,
                product_name TEXT NOT NULL REFERENCES products(name),
                quantity REAL NOT NULL,
                PRIMARY KEY (withdrawal_id, product_name)
            );
            INSERT INTO users VALUES ('legacy@example.com');
            INSERT INTO products VALUES ('Producto histórico');
            INSERT INTO products VALUES ('Producto del combo histórico');
            INSERT INTO combos VALUES ('Combo histórico');
            INSERT INTO stock_withdrawals(product_name, date, quantity, reason, user_email)
            VALUES ('Producto histórico', '2026-11-29', 1, 'personal', 'legacy@example.com');
            INSERT INTO stock_combo_withdrawals(combo_name, date, quantity, reason, user_email)
            VALUES ('Combo histórico', '2026-11-29', 1, 'gift', 'legacy@example.com');
            INSERT INTO stock_combo_withdrawal_products(withdrawal_id, product_name, quantity)
            VALUES (1, 'Producto del combo histórico', 2);
            SQL);
        ensureWithdrawalReasonSchema($legacyReasonsPdo);
        ensureWithdrawalReasonSchema($legacyReasonsPdo);
        $legacyProductWithdrawal = $legacyReasonsPdo->query('SELECT product_name, reason FROM stock_withdrawals WHERE id = 1')->fetch();
        $legacyComboWithdrawal = $legacyReasonsPdo->query('SELECT combo_name, reason FROM stock_combo_withdrawals WHERE id = 1')->fetch();
        $legacyComboProduct = $legacyReasonsPdo->query('SELECT product_name, quantity FROM stock_combo_withdrawal_products WHERE withdrawal_id = 1')->fetch();
        if (!$legacyProductWithdrawal || $legacyProductWithdrawal['product_name'] !== 'Producto histórico' || $legacyProductWithdrawal['reason'] !== 'personal'
            || !$legacyComboWithdrawal || $legacyComboWithdrawal['combo_name'] !== 'Combo histórico' || $legacyComboWithdrawal['reason'] !== 'gift'
            || !$legacyComboProduct || $legacyComboProduct['product_name'] !== 'Producto del combo histórico' || (float)$legacyComboProduct['quantity'] !== 2.0
            || $legacyReasonsPdo->query('PRAGMA foreign_key_check')->fetchAll() !== []) {
            throw new RuntimeException('La migración debe conservar los retiros históricos y los productos asociados a combos.');
        }
        $legacyReasonsPdo->exec("INSERT INTO stock_withdrawals(product_name, date, quantity, reason, user_email) VALUES ('Producto histórico', '2026-11-30', 1, 'lost', 'legacy@example.com')");
        $legacyReasonsPdo->exec("INSERT INTO stock_combo_withdrawals(combo_name, date, quantity, reason, user_email) VALUES ('Combo histórico', '2026-11-30', 1, 'lost', 'legacy@example.com')");
        $legacyReasonsPdo->exec("INSERT INTO stock_withdrawals(product_name, date, quantity, reason, user_email) VALUES ('Producto histórico', '2026-12-01', 1, 'damaged', 'legacy@example.com')");
        $legacyReasonsPdo->exec("INSERT INTO stock_combo_withdrawals(combo_name, date, quantity, reason, user_email) VALUES ('Combo histórico', '2026-12-01', 1, 'damaged', 'legacy@example.com')");

        $pdo->prepare('INSERT INTO users(email) VALUES (?)')->execute(['retirador@gmail.com']);
        $pdo->prepare('INSERT INTO users(email) VALUES (?)')->execute(['editor@gmail.com']);
        $_SESSION['user_email'] = 'retirador@gmail.com';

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
        if ($pdo->query('SELECT user_email FROM stock_withdrawals WHERE id = ' . $personalWithdrawalId)->fetchColumn() !== 'retirador@gmail.com') {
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
        if ($pdo->query('SELECT user_email FROM stock_withdrawals WHERE id = ' . $personalWithdrawalId)->fetchColumn() !== 'retirador@gmail.com') {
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
        ]);
        if ($renamedProduct !== $productName
            || (int)$pdo->query("SELECT COUNT(*) FROM stock_withdrawals WHERE product_name = " . $pdo->quote($productName))->fetchColumn() !== 2) {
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
            || abs((float)$pdo->query('SELECT sale_price_usd FROM stock_withdrawals WHERE id = ' . (int)$directCost['id'])->fetchColumn() - 2) > 0.0001) {
            throw new RuntimeException('El valor de un retiro de producto debe usar y guardar el precio de venta vigente al anotarlo.');
        }
        if (!$comboCost || $comboCost['reason'] !== 'lost' || abs((float)($comboCost['withdrawal_value_usd'] ?? 0) - 10) > 0.0001 || (int)($comboCost['value_complete'] ?? 0) !== 1
            || abs((float)$pdo->query('SELECT sale_price_usd FROM stock_combo_withdrawals WHERE id = ' . (int)$comboCost['id'])->fetchColumn() - 10) > 0.0001) {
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

require dirname(__DIR__) . '/api.php';