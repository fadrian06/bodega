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
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $tableExists = $mysql
            ? $pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'sales'")->fetchColumn()
            : $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'sales'")->fetchColumn();
        if ($tableExists === false) {
            throw new RuntimeException('Debe existir una tabla para registrar ventas.');
        }
        $saleColumns = array_column($pdo->query($mysql ? 'SHOW COLUMNS FROM sales' : 'PRAGMA table_info(sales)')->fetchAll(), $mysql ? 'Field' : 'name');
        $itemColumns = array_column($pdo->query($mysql ? 'SHOW COLUMNS FROM sale_items' : 'PRAGMA table_info(sale_items)')->fetchAll(), $mysql ? 'Field' : 'name');
        $snapshotColumns = array_column($pdo->query($mysql ? 'SHOW COLUMNS FROM sale_combo_item_products' : 'PRAGMA table_info(sale_combo_item_products)')->fetchAll(), $mysql ? 'Field' : 'name');
        foreach (['id', 'date', 'client_nickname'] as $column) {
            if (!in_array($column, $saleColumns, true)) {
                throw new RuntimeException("Falta la columna {$column} en el historial de ventas.");
            }
        }
        foreach (['id', 'sale_id', 'item_type', 'product_name', 'combo_name', 'quantity', 'unit_price_usd'] as $column) {
            if (!in_array($column, $itemColumns, true)) {
                throw new RuntimeException("Falta la columna {$column} en los artículos de ventas.");
            }
        }
        foreach (['sale_item_id', 'product_name', 'quantity'] as $column) {
            if (!in_array($column, $snapshotColumns, true)) {
                throw new RuntimeException("Falta la columna {$column} en la composición histórica de combos vendidos.");
            }
        }
        $paymentColumns = array_column($pdo->query($mysql ? 'SHOW COLUMNS FROM sale_payments' : 'PRAGMA table_info(sale_payments)')->fetchAll(), $mysql ? 'Field' : 'name');
        foreach (['id', 'sale_id', 'amount', 'currency', 'exchange_rate', 'paid_at'] as $column) {
            if (!in_array($column, $paymentColumns, true)) {
                throw new RuntimeException("Falta la columna {$column} en los pagos de ventas.");
            }
        }
        if (!$mysql) {
            $legacyPdo = new PDO('sqlite::memory:');
            $legacyPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $legacyPdo->exec("CREATE TABLE clients (nickname TEXT PRIMARY KEY); CREATE TABLE products (name TEXT PRIMARY KEY); CREATE TABLE combos (name TEXT PRIMARY KEY); CREATE TABLE sales (id INTEGER PRIMARY KEY AUTOINCREMENT, date TEXT NOT NULL); CREATE TABLE sale_items (id INTEGER PRIMARY KEY AUTOINCREMENT, sale_id INTEGER NOT NULL REFERENCES sales(id) ON DELETE CASCADE, item_type TEXT NOT NULL, product_name TEXT REFERENCES products(name), combo_name TEXT REFERENCES combos(name), quantity REAL NOT NULL, unit_price_usd REAL NOT NULL); INSERT INTO sales(date) VALUES ('2026-11-28'); INSERT INTO products(name) VALUES ('Legacy product'); INSERT INTO sale_items(sale_id, item_type, product_name, quantity, unit_price_usd) VALUES (1, 'product', 'Legacy product', 2, 5)");
            ensureSalesSchema($legacyPdo);
            $legacyColumns = array_column($legacyPdo->query('PRAGMA table_info(sales)')->fetchAll(), 'name');
            $legacyPayment = $legacyPdo->query('SELECT sale_id, amount, currency FROM sale_payments')->fetch();
            if (!in_array('client_nickname', $legacyColumns, true) || $legacyPdo->query('SELECT date FROM sales WHERE id = 1')->fetchColumn() !== '2026-11-28' || $legacyPdo->query('SELECT client_nickname FROM sales WHERE id = 1')->fetchColumn() !== 'Cliente histórico' || !$legacyPayment || (int)$legacyPayment['sale_id'] !== 1 || (float)$legacyPayment['amount'] !== 10.0 || $legacyPayment['currency'] !== 'USD') {
                throw new RuntimeException('La migración debe asignar cliente y pago a ventas anteriores sin perder sus datos.');
            }
        }

        $assertNear = static function (float $actual, float $expected, string $field): void {
            if (abs($actual - $expected) > 0.0001) {
                throw new RuntimeException("{$field}: esperado {$expected}, recibido {$actual}.");
            }
        };
        $assertRejected = static function (callable $operation, string $message): void {
            try {
                $operation();
                throw new RuntimeException($message);
            } catch (ApiException) {
            }
        };

        $pdo->prepare('INSERT INTO users(email) VALUES (?)')->execute(['sales-test@gmail.com']);
        $_SESSION['user_email'] = 'sales-test@gmail.com';
        foreach ([['Arroz venta', 10], ['Jabón venta', 20]] as $index => [$name, $stock]) {
            $pdo->prepare('INSERT INTO products(code, name, official_name, sale_price_usd, fiado_price_usd) VALUES (?, ?, ?, 2, 1.5)')->execute(['SALE-PROD-' . $index, $name, $name]);
            $pdo->prepare('INSERT INTO product_opening_stocks(product_name, quantity) VALUES (?, ?)')->execute([$name, $stock]);
        }
        saveEntity($pdo, 'combo', [
            'name' => 'Combo de venta',
            'sale_price_usd' => '7',
            'fiado_price_usd' => '6',
            'items' => [
                ['product_name' => 'Arroz venta', 'quantity' => '1'],
                ['product_name' => 'Jabón venta', 'quantity' => '3'],
            ],
        ]);

        $saleId = saveEntity($pdo, 'sale', [
            'sale_date' => '2026-11-29',
            'client_id' => 'Cliente venta',
            'items' => [
                ['item_type' => 'product', 'product_id' => 'Arroz venta', 'quantity' => '2', 'unit_price_usd' => '3'],
                ['item_type' => 'combo', 'product_id' => 'Combo de venta', 'quantity' => '2', 'unit_price_usd' => '7'],
            ],
            'payments' => [
                ['amount' => '10', 'currency' => 'USD'],
                ['amount' => '500', 'currency' => 'BS', 'exchange_rate' => '50'],
            ],
        ]);
        if (!is_int($saleId)) {
            throw new RuntimeException('Registrar una venta debe devolver su identificador.');
        }
        $assertNear(availableProductStock($pdo, 'Arroz venta'), 6, 'Stock después de vender productos y combos');
        $assertNear(availableProductStock($pdo, 'Jabón venta'), 14, 'Stock de los componentes del combo vendido');
        $sale = array_values(array_filter(dashboardData($pdo)['sales'], static fn(array $item): bool => (int)$item['id'] === $saleId))[0] ?? null;
        if (!$sale || $sale['sale_date'] !== '2026-11-29' || $sale['client_name'] !== 'Cliente venta' || count($sale['items']) !== 2) {
            throw new RuntimeException('El listado debe incluir la venta, su cliente, fecha y artículos.');
        }
        $assertNear((float)$sale['total_usd'], 20, 'Total de la venta');
        $assertNear((float)$sale['paid_usd'], 20, 'Pagos iniciales de la venta');
        $assertNear((float)$sale['balance_usd'], 0, 'Una venta registrada debe quedar pagada');
        if ((int)$pdo->query("SELECT COUNT(*) FROM clients WHERE nickname = 'Cliente venta'")->fetchColumn() !== 1) {
            throw new RuntimeException('Registrar una venta debe crear el cliente escrito si aún no existe.');
        }
        $assertRejected(static fn() => saveEntity($pdo, 'sale', [
            'sale_date' => '2026-11-29',
            'items' => [['item_type' => 'product', 'product_id' => 'Arroz venta', 'quantity' => '1', 'unit_price_usd' => '3']],
            'payments' => [['amount' => '3', 'currency' => 'USD']],
        ]), 'No debe permitirse registrar una venta sin cliente.');
        $assertRejected(static fn() => savePayment($pdo, 'sale', [
            'sale_id' => $saleId,
            'amount' => '1',
            'currency' => 'USD',
        ]), 'No debe permitirse registrar un abono parcial a una venta.');
        $sale = array_values(array_filter(dashboardData($pdo)['sales'], static fn(array $item): bool => (int)$item['id'] === $saleId))[0] ?? null;
        $assertNear((float)$sale['paid_usd'], 20, 'Los pagos de venta en dólares y bolívares se convierten al total pagado');
        $assertNear((float)$sale['balance_usd'], 0, 'La venta no queda con saldo pendiente');
        if (count($sale['payments']) !== 2 || $sale['payments'][0]['currency'] !== 'BS') {
            throw new RuntimeException('El detalle de venta debe incluir su historial de pagos y monedas.');
        }
        $assertRejected(static fn() => savePayment($pdo, 'sale', [
            'sale_id' => $saleId,
            'amount' => '1',
            'currency' => 'USD',
        ]), 'No debe permitirse añadir pagos después de pagar la venta completa.');
        $dashboardOnly = filterDashboardData(dashboardData($pdo), ['dashboard']);
        if ($dashboardOnly['dashboard']['sales_count'] !== 0 || array_filter($dashboardOnly['dashboard']['latest'], static fn(array $item): bool => $item['type'] === 'sale')) {
            throw new RuntimeException('El resumen no debe filtrar detalles o totales de ventas a roles sin ese permiso.');
        }
        $snapshot = $pdo->prepare('SELECT product_name, quantity FROM sale_combo_item_products WHERE sale_item_id = ? ORDER BY product_name');
        $comboItemId = (int)$pdo->query("SELECT id FROM sale_items WHERE sale_id = {$saleId} AND item_type = 'combo'")->fetchColumn();
        $snapshot->execute([$comboItemId]);
        if (count($snapshot->fetchAll()) !== 2) {
            throw new RuntimeException('La venta de combo debe guardar una instantánea de sus componentes.');
        }

        $assertRejected(static fn() => saveEntity($pdo, 'sale', [
            'sale_date' => '2026-11-29',
            'client_id' => 'Cliente venta',
            'items' => [['item_type' => 'product', 'product_id' => 'Arroz venta', 'quantity' => '99', 'unit_price_usd' => '2']],
        ]), 'No debe permitirse vender más unidades que las disponibles.');

        saveEntity($pdo, 'sale', [
            'id' => $saleId,
            'sale_date' => '2026-11-28',
            'client_id' => 'Cliente venta',
            'items' => [
                ['item_type' => 'product', 'product_id' => 'Arroz venta', 'quantity' => '1', 'unit_price_usd' => '3,25'],
                ['item_type' => 'combo', 'product_id' => 'Combo de venta', 'quantity' => '1', 'unit_price_usd' => '16,75'],
            ],
        ]);
        $assertNear(availableProductStock($pdo, 'Arroz venta'), 8, 'Editar la venta debe reemplazar el movimiento anterior');
        $assertNear(availableProductStock($pdo, 'Jabón venta'), 17, 'Editar una venta conserva el stock correcto del combo');
        $updatedSale = array_values(array_filter(dashboardData($pdo)['sales'], static fn(array $item): bool => (int)$item['id'] === $saleId))[0] ?? null;
        if (!$updatedSale || $updatedSale['sale_date'] !== '2026-11-28') {
            throw new RuntimeException('Editar una venta debe actualizar su fecha y conservar el mismo registro.');
        }
        $assertNear((float)$updatedSale['total_usd'], 20, 'Total de la venta editada');
        $assertNear((float)$updatedSale['paid_usd'], 20, 'Editar la venta debe conservar los pagos');
        $assertNear((float)$updatedSale['balance_usd'], 0, 'La venta editada debe continuar pagada');
        $comboItemId = (int)$pdo->query("SELECT id FROM sale_items WHERE sale_id = {$saleId} AND item_type = 'combo'")->fetchColumn();

        $assertRejected(static fn() => saveEntity($pdo, 'sale', [
            'id' => $saleId,
            'sale_date' => '2026-11-28',
            'client_id' => 'Cliente venta',
            'items' => [['item_type' => 'product', 'product_id' => 'Arroz venta', 'quantity' => '3', 'unit_price_usd' => '3']],
        ]), 'No debe permitirse editar una venta por debajo de lo que ya se pagó.');
        $assertNear((float)array_values(array_filter(dashboardData($pdo)['sales'], static fn(array $item): bool => (int)$item['id'] === $saleId))[0]['total_usd'], 20, 'La venta y los pagos deben preservarse si la edición deja una diferencia');

        $assertRejected(static fn() => saveEntity($pdo, 'sale', [
            'id' => $saleId,
            'sale_date' => '2026-11-28',
            'items' => [['item_type' => 'combo', 'product_id' => 'Combo de venta', 'quantity' => '99', 'unit_price_usd' => '8']],
        ]), 'Una edición inválida debe rechazarse sin perder la venta anterior.');
        $assertNear(availableProductStock($pdo, 'Arroz venta'), 8, 'Una edición rechazada debe revertir la transacción');
        $assertNear((float)array_values(array_filter(dashboardData($pdo)['sales'], static fn(array $item): bool => (int)$item['id'] === $saleId))[0]['total_usd'], 20, 'La venta original permanece tras un error');

        saveEntity($pdo, 'combo', [
            'original_name' => 'Combo de venta',
            'name' => 'Combo de venta',
            'sale_price_usd' => '8',
            'fiado_price_usd' => '6',
            'items' => [
                ['product_name' => 'Arroz venta', 'quantity' => '2'],
                ['product_name' => 'Jabón venta', 'quantity' => '2'],
            ],
        ]);
        $snapshot->execute([$comboItemId]);
        if (count($snapshot->fetchAll()) !== 2) {
            throw new RuntimeException('Editar la composición del combo no debe modificar la instantánea de la venta anterior.');
        }
        $salePaymentId = (int)$pdo->query("SELECT id FROM sale_payments WHERE sale_id = {$saleId} ORDER BY id LIMIT 1")->fetchColumn();
        $assertRejected(static fn() => deletePayment($pdo, 'sale', ['id' => $salePaymentId]), 'No debe permitirse eliminar un pago si deja la venta parcialmente pagada.');
        $afterPaymentDeletion = array_values(array_filter(dashboardData($pdo)['sales'], static fn(array $item): bool => (int)$item['id'] === $saleId))[0] ?? null;
        $assertNear((float)$afterPaymentDeletion['paid_usd'], 20, 'Una venta siempre debe conservar los pagos completos');
        $assertNear((float)$afterPaymentDeletion['balance_usd'], 0, 'La venta conserva saldo cero después de rechazar el borrado');
        $assertRejected(static fn() => deleteEntity($pdo, 'combo', 'Combo de venta'), 'No debe permitirse borrar un combo con ventas históricas.');

        deleteEntity($pdo, 'sale', $saleId);
        $assertNear(availableProductStock($pdo, 'Arroz venta'), 10, 'Eliminar una venta debe devolver el producto al inventario');
        $assertNear(availableProductStock($pdo, 'Jabón venta'), 20, 'Eliminar una venta debe devolver los componentes del combo');
        if (dashboardData($pdo)['sales'] !== [] || (int)$pdo->query('SELECT COUNT(*) FROM sale_combo_item_products')->fetchColumn() !== 0) {
            throw new RuntimeException('Al borrar la venta se deben eliminar sus detalles e instantáneas.');
        }

        $restricted = filterDashboardData(dashboardData($pdo), ['dashboard', 'sales']);
        if ($restricted['sales'] !== [] || !in_array('sales', array_keys(rolePermissionCatalog()), true) || permissionForEntity('sale') !== 'sales') {
            throw new RuntimeException('Ventas debe tener permiso propio y no mostrarse en los datos si no hay registros.');
        }

        fwrite(STDOUT, "sales-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';