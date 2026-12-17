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
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $tableExists = static function (string $table) use ($pdo, $mysql): bool {
            $query = $mysql
                ? $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?')
                : $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
            $query->execute([$table]);
            return $query->fetchColumn() !== false;
        };
        if (!$tableExists('sales')) {
            throw new RuntimeException('Debe existir una tabla para registrar ventas.');
        }
        $saleColumns = array_column($pdo->query($mysql ? 'SHOW COLUMNS FROM sales' : 'PRAGMA table_info(sales)')->fetchAll(), $mysql ? 'Field' : 'name');
        $productColumns = array_column($pdo->query($mysql ? 'SHOW COLUMNS FROM sale_products' : 'PRAGMA table_info(sale_products)')->fetchAll(), $mysql ? 'Field' : 'name');
        $comboColumns = array_column($pdo->query($mysql ? 'SHOW COLUMNS FROM sale_combos' : 'PRAGMA table_info(sale_combos)')->fetchAll(), $mysql ? 'Field' : 'name');
        $snapshotColumns = array_column($pdo->query($mysql ? 'SHOW COLUMNS FROM sale_combo_products' : 'PRAGMA table_info(sale_combo_products)')->fetchAll(), $mysql ? 'Field' : 'name');
        if ($tableExists('sale_items') || $tableExists('sale_combo_item_products')) {
            throw new RuntimeException('El esquema vigente no debe crear las tablas antiguas de artículos de ventas.');
        }
        foreach (['id', 'date', 'client_nickname'] as $column) {
            if (!in_array($column, $saleColumns, true)) {
                throw new RuntimeException("Falta la columna {$column} en el historial de ventas.");
            }
        }
        foreach (['id', 'sale_id', 'product_name', 'quantity', 'unit_price_usd'] as $column) {
            if (!in_array($column, $productColumns, true)) {
                throw new RuntimeException("Falta la columna {$column} en los productos vendidos.");
            }
        }
        if (in_array('item_type', $productColumns, true) || in_array('combo_name', $productColumns, true)) {
            throw new RuntimeException('sale_products no debe conservar item_type ni combo_name.');
        }
        foreach (['id', 'sale_id', 'combo_name', 'quantity', 'unit_price_usd'] as $column) {
            if (!in_array($column, $comboColumns, true)) {
                throw new RuntimeException("Falta la columna {$column} en los combos vendidos.");
            }
        }
        foreach (['sale_combo_id', 'product_name', 'quantity'] as $column) {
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

        if (!$mysql) {
            $migrationPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $migrationPdo->exec('PRAGMA foreign_keys = ON');
            $migrationPdo->exec(<<<'SQL'
                CREATE TABLE clients (nickname TEXT PRIMARY KEY NOT NULL);
                CREATE TABLE products (name TEXT PRIMARY KEY NOT NULL);
                CREATE TABLE combos (name TEXT PRIMARY KEY NOT NULL);
                CREATE TABLE sales (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    date TEXT NOT NULL,
                    client_nickname TEXT NOT NULL REFERENCES clients(nickname) ON UPDATE CASCADE ON DELETE RESTRICT
                );
                CREATE TABLE sale_payments (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    sale_id INTEGER NOT NULL REFERENCES sales(id) ON DELETE CASCADE,
                    amount REAL NOT NULL,
                    currency TEXT NOT NULL,
                    exchange_rate REAL NOT NULL,
                    paid_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
                INSERT INTO clients(nickname) VALUES ('Cliente existente');
                INSERT INTO sales(id, date, client_nickname) VALUES (7, '2026-11-28', 'Cliente existente');
                INSERT INTO sale_payments(sale_id, amount, currency, exchange_rate) VALUES (7, 4, 'USD', 1);
                SQL);
            ensureSalesSchema($migrationPdo);
            $legacySale = $migrationPdo->query('SELECT date, client_nickname FROM sales WHERE id = 7')->fetch();
            if (!$legacySale || $legacySale['date'] !== '2026-11-28' || $legacySale['client_nickname'] !== 'Cliente existente'
                || (int)$migrationPdo->query('SELECT COUNT(*) FROM sale_payments WHERE sale_id = 7')->fetchColumn() !== 1) {
                throw new RuntimeException('La migración debe preservar las ventas existentes y sus pagos.');
            }
            $migrationPdo->exec("INSERT INTO sales(date, client_nickname) VALUES ('2026-11-30', NULL)");
            if ($migrationPdo->query('PRAGMA foreign_key_check')->fetch()) {
                throw new RuntimeException('La migración debe conservar las relaciones foráneas de las ventas.');
            }
        }

        $clientColumn = $mysql
            ? $pdo->query("SHOW COLUMNS FROM sales LIKE 'client_nickname'")->fetch()
            : array_values(array_filter($pdo->query('PRAGMA table_info(sales)')->fetchAll(), static fn(array $column): bool => $column['name'] === 'client_nickname'))[0] ?? null;
        $clientOptional = $mysql ? ($clientColumn['Null'] ?? '') === 'YES' : (int)($clientColumn['notnull'] ?? 1) === 0;
        if (!$clientOptional) {
            throw new RuntimeException('Las ventas deben permitir que el cliente sea nulo.');
        }

        $pdo->prepare('INSERT INTO users(email) VALUES (?)')->execute(['sales-test@gmail.com']);
        $_SESSION['user_email'] = 'sales-test@gmail.com';
        foreach ([['Arroz venta', 10], ['Jabón venta', 20]] as $index => [$name, $stock]) {
            $pdo->prepare('INSERT INTO products(code, name, sale_price_usd, fiado_price_usd, initial_stock) VALUES (?, ?, 2, 1.5, ?)')->execute(['SALE-PROD-' . $index, $name, $stock]);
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
        $productSaleItems = array_values(array_filter($sale['items'], static fn(array $item): bool => $item['item_type'] === 'product'));
        $comboSaleItems = array_values(array_filter($sale['items'], static fn(array $item): bool => $item['item_type'] === 'combo'));
        if (count($productSaleItems) !== 1 || $productSaleItems[0]['components'] !== [] || count($comboSaleItems) !== 1 || count($comboSaleItems[0]['components']) !== 2) {
            throw new RuntimeException('Las instantáneas de componentes deben aparecer solo en sus combos, incluso cuando las tablas tengan IDs coincidentes.');
        }
        $assertNear((float)$sale['total_usd'], 20, 'Total de la venta');
        $assertNear((float)$sale['paid_usd'], 20, 'Pagos iniciales de la venta');
        $assertNear((float)$sale['balance_usd'], 0, 'Una venta registrada debe quedar pagada');
        if ((int)$pdo->query("SELECT COUNT(*) FROM clients WHERE nickname = 'Cliente venta'")->fetchColumn() !== 1) {
            throw new RuntimeException('Registrar una venta debe crear el cliente escrito si aún no existe.');
        }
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
        $snapshot = $pdo->prepare('SELECT product_name, quantity FROM sale_combo_products WHERE sale_combo_id = ? ORDER BY product_name');
        $saleComboId = (int)$pdo->query("SELECT id FROM sale_combos WHERE sale_id = {$saleId}")->fetchColumn();
        $snapshot->execute([$saleComboId]);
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
        $saleComboId = (int)$pdo->query("SELECT id FROM sale_combos WHERE sale_id = {$saleId}")->fetchColumn();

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
        $snapshot->execute([$saleComboId]);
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
        if (dashboardData($pdo)['sales'] !== [] || (int)$pdo->query('SELECT COUNT(*) FROM sale_combo_products')->fetchColumn() !== 0) {
            throw new RuntimeException('Al borrar la venta se deben eliminar sus detalles e instantáneas.');
        }

        $anonymousSaleId = saveEntity($pdo, 'sale', [
            'sale_date' => '2026-11-30',
            'client_id' => '',
            'items' => [['item_type' => 'product', 'product_id' => 'Arroz venta', 'quantity' => '1', 'unit_price_usd' => '2']],
            'payments' => [['amount' => '2', 'currency' => 'USD']],
        ]);
        $anonymousSale = array_values(array_filter(dashboardData($pdo)['sales'], static fn(array $item): bool => (int)$item['id'] === $anonymousSaleId))[0] ?? null;
        if (!$anonymousSale || $anonymousSale['client_id'] !== null || $anonymousSale['client_name'] !== null) {
            throw new RuntimeException('La venta sin cliente debe guardarse sin asociarse a un cliente.');
        }
        if ($pdo->query('SELECT client_nickname FROM sales WHERE id = ' . (int)$anonymousSaleId)->fetchColumn() !== null) {
            throw new RuntimeException('La venta sin cliente debe guardar una relación nula, no un apodo vacío.');
        }
        if ((int)$pdo->query("SELECT COUNT(*) FROM clients WHERE nickname = ''")->fetchColumn() !== 0) {
            throw new RuntimeException('Registrar una venta sin cliente no debe crear un cliente vacío.');
        }
        deleteEntity($pdo, 'sale', $anonymousSaleId);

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

require dirname(__DIR__) . '/routes/api.php';