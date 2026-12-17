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
        $clientColumns = array_column($pdo->query('PRAGMA table_info(clients)')->fetchAll(), 'name');
        if (!in_array('pricing_mode', $clientColumns, true)) {
            throw new RuntimeException('Falta guardar la modalidad de precios de cada cliente.');
        }

        $legacyPdo = new PDO('sqlite::memory:');
        $legacyPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $legacyPdo->exec("CREATE TABLE clients (nickname TEXT PRIMARY KEY NOT NULL); INSERT INTO clients(nickname) VALUES ('Cliente antiguo')");
        ensureClientPricingSchema($legacyPdo);
        ensureClientPricingSchema($legacyPdo);
        $legacyMode = $legacyPdo->query("SELECT pricing_mode FROM clients WHERE nickname = 'Cliente antiguo'")->fetchColumn();
        if ($legacyMode !== 'normal') {
            throw new RuntimeException('Los clientes existentes deben migrar a modalidad normal.');
        }

        $assertNear = static function (float $actual, float $expected, string $message): void {
            if (abs($actual - $expected) > 0.0001) {
                throw new RuntimeException("{$message}: esperado {$expected}, recibido {$actual}.");
            }
        };
        $assertRejected = static function (callable $operation, string $message): void {
            try {
                $operation();
                throw new RuntimeException($message);
            } catch (ApiException) {
            }
        };

        $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)')->execute(['Proveedor de precios', 'J-PRICE-1']);
        foreach ([['Arroz pricing', 'PRICE-ARROZ', 20, 1.25, 1.5], ['Jabón pricing', 'PRICE-JABON', 10, 2, 3]] as [$name, $code, $salePrice, $fiadoPrice, $cost]) {
            $pdo->prepare('INSERT INTO products(code, name, sale_price_usd, fiado_price_usd, initial_stock) VALUES (?, ?, ?, ?, 50)')
                ->execute([$code, $name, $salePrice, $fiadoPrice]);
            $purchaseId = 'BUY-' . $code;
            $pdo->prepare('INSERT INTO purchases(id, supplier_rif, date, time, exchange_rate, customer_name, vat_usd) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$purchaseId, 'J-PRICE-1', '2026-12-01', '', 0, '', 0]);
            $pdo->prepare('INSERT INTO purchase_products(purchase_id, product_name, quantity, subtotal, currency) VALUES (?, ?, ?, ?, ?)')
                ->execute([$purchaseId, $name, 1, $cost, 'USD']);
        }
        saveEntity($pdo, 'combo', [
            'name' => 'Combo pricing',
            'sale_price_usd' => '15',
            'fiado_price_usd' => '12',
            'items' => [
                ['product_name' => 'Arroz pricing', 'quantity' => '1'],
                ['product_name' => 'Jabón pricing', 'quantity' => '2'],
            ],
        ]);

        saveEntity($pdo, 'client', ['nickname' => 'Cliente normal', 'pricing_mode' => 'normal']);
        $normalSaleId = saveSale($pdo, [
            'sale_date' => '2026-12-02',
            'client_id' => 'Cliente normal',
            'items' => [['item_type' => 'product', 'product_id' => 'Arroz pricing', 'quantity' => '1', 'unit_price_usd' => '4.5']],
            'payments' => [['amount' => '4.5', 'currency' => 'USD']],
        ]);
        $assertNear((float)$pdo->query('SELECT unit_price_usd FROM sale_products WHERE sale_id = ' . (int)$normalSaleId)->fetchColumn(), 4.5, 'En modo normal se admite editar el precio de venta');

        $openFiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente normal',
            'fiado_date' => '2026-12-02',
            'items' => [
                ['item_type' => 'product', 'product_id' => 'Arroz pricing', 'quantity' => '1', 'unit_price_usd' => '4'],
                ['item_type' => 'combo', 'product_id' => 'Combo pricing', 'quantity' => '1', 'unit_price_usd' => '8'],
            ],
        ]);
        savePayment($pdo, 'fiado', ['fiado_id' => $openFiadoId, 'amount' => '1', 'currency' => 'USD']);
        $paidFiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente normal',
            'fiado_date' => '2026-12-02',
            'items' => [['item_type' => 'product', 'product_id' => 'Arroz pricing', 'quantity' => '1', 'unit_price_usd' => '5']],
        ]);
        savePayment($pdo, 'fiado', ['fiado_id' => $paidFiadoId, 'amount' => '5', 'currency' => 'USD']);
        $modePaidFiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente normal',
            'fiado_date' => '2026-12-02',
            'items' => [['item_type' => 'product', 'product_id' => 'Arroz pricing', 'quantity' => '1', 'unit_price_usd' => '2']],
        ]);
        savePayment($pdo, 'fiado', ['fiado_id' => $modePaidFiadoId, 'amount' => '1.8', 'currency' => 'USD']);

        saveEntity($pdo, 'client', ['original_nickname' => 'Cliente normal', 'nickname' => 'Cliente normal', 'pricing_mode' => 'venta']);
        $assertNear((float)$pdo->query('SELECT product_fiado_price_usd FROM fiado_products WHERE fiado_id = ' . $openFiadoId)->fetchColumn(), 20, 'Cambiar a venta debe actualizar productos de fiados con saldo');
        $assertNear((float)$pdo->query('SELECT combo_fiado_price_usd FROM fiado_combos WHERE fiado_id = ' . $openFiadoId)->fetchColumn(), 15, 'Cambiar a venta debe actualizar combos de fiados con saldo');
        $assertNear((float)$pdo->query('SELECT product_fiado_price_usd FROM fiado_products WHERE fiado_id = ' . $paidFiadoId)->fetchColumn(), 5, 'Cambiar modalidad no debe alterar fiados pagados');
        $assertNear((float)$pdo->query('SELECT amount FROM fiado_payments WHERE fiado_id = ' . $paidFiadoId)->fetchColumn(), 5, 'Cambiar modalidad no debe alterar pagos registrados');

        $ventaSaleId = saveSale($pdo, [
            'sale_date' => '2026-12-03',
            'client_id' => 'Cliente normal',
            'items' => [
                ['item_type' => 'product', 'product_id' => 'Arroz pricing', 'quantity' => '1', 'unit_price_usd' => '0.01'],
                ['item_type' => 'combo', 'product_id' => 'Combo pricing', 'quantity' => '1', 'unit_price_usd' => '0.01'],
            ],
            'payments' => [['amount' => '35', 'currency' => 'USD']],
        ]);
        $assertNear((float)$pdo->query('SELECT unit_price_usd FROM sale_products WHERE sale_id = ' . $ventaSaleId)->fetchColumn(), 20, 'Modalidad venta debe imponer el precio de venta del producto');
        $assertNear((float)$pdo->query('SELECT unit_price_usd FROM sale_combos WHERE sale_id = ' . $ventaSaleId)->fetchColumn(), 15, 'Modalidad venta debe imponer el precio de venta del combo');

        saveEntity($pdo, 'client', ['original_nickname' => 'Cliente normal', 'nickname' => 'Cliente normal', 'pricing_mode' => 'compra']);
        $assertNear((float)$pdo->query('SELECT product_fiado_price_usd FROM fiado_products WHERE fiado_id = ' . $openFiadoId)->fetchColumn(), 1.5, 'Cambiar a compra debe actualizar productos fiados abiertos a su último costo');
        $assertNear((float)$pdo->query('SELECT combo_fiado_price_usd FROM fiado_combos WHERE fiado_id = ' . $openFiadoId)->fetchColumn(), 7.5, 'El costo del combo debe respetar su composición histórica');
        $assertNear((float)$pdo->query('SELECT product_fiado_price_usd FROM fiado_products WHERE fiado_id = ' . $modePaidFiadoId)->fetchColumn(), 1.5, 'El recálculo puede dejar cubierto un fiado parcialmente pagado si los pagos superan el nuevo total');
        $modePaidFiado = array_values(array_filter(dashboardData($pdo)['fiados'], static fn(array $fiado): bool => (int)$fiado['id'] === $modePaidFiadoId))[0] ?? null;
        $assertNear((float)($modePaidFiado['balance_usd'] ?? -1), 0, 'El saldo recalculado no debe mostrarse negativo si los pagos cubren el nuevo total');

        $compraSaleId = saveSale($pdo, [
            'sale_date' => '2026-12-04',
            'client_id' => 'Cliente normal',
            'items' => [['item_type' => 'product', 'product_id' => 'Arroz pricing', 'quantity' => '1', 'unit_price_usd' => '99']],
            'payments' => [['amount' => '1.5', 'currency' => 'USD']],
        ]);
        $assertNear((float)$pdo->query('SELECT unit_price_usd FROM sale_products WHERE sale_id = ' . $compraSaleId)->fetchColumn(), 1.5, 'Modalidad compra debe imponer el último costo registrado');

        $compraFiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente normal',
            'fiado_date' => '2026-12-04',
            'items' => [
                ['item_type' => 'combo', 'product_id' => 'Combo pricing', 'quantity' => '1', 'unit_price_usd' => '99'],
                ['item_type' => 'product', 'product_id' => 'Arroz pricing', 'quantity' => '1', 'unit_price_usd' => '99'],
            ],
        ]);
        $assertNear((float)$pdo->query('SELECT combo_fiado_price_usd FROM fiado_combos WHERE fiado_id = ' . $compraFiadoId)->fetchColumn(), 7.5, 'Modalidad compra debe calcular el precio del combo desde sus componentes');
        $assertNear((float)$pdo->query('SELECT product_fiado_price_usd FROM fiado_products WHERE fiado_id = ' . $compraFiadoId)->fetchColumn(), 1.5, 'Modalidad compra debe imponer el costo del producto en fiados nuevos');

        saveEntity($pdo, 'client', ['original_nickname' => 'Cliente normal', 'nickname' => 'Cliente normal', 'pricing_mode' => 'normal']);
        $assertNear((float)$pdo->query('SELECT product_fiado_price_usd FROM fiado_products WHERE fiado_id = ' . $openFiadoId)->fetchColumn(), 1.25, 'Volver a normal debe restaurar el precio de fiado del catálogo en saldos abiertos');
        $assertNear((float)$pdo->query('SELECT combo_fiado_price_usd FROM fiado_combos WHERE fiado_id = ' . $openFiadoId)->fetchColumn(), 12, 'Volver a normal debe restaurar el precio de fiado del combo');
        $assertNear((float)$pdo->query('SELECT product_fiado_price_usd FROM fiado_products WHERE fiado_id = ' . $modePaidFiadoId)->fetchColumn(), 1.5, 'El cambio posterior no debe alterar un fiado que ya quedó cubierto');

        $pdo->prepare('INSERT INTO products(code, name, sale_price_usd, fiado_price_usd, initial_stock) VALUES (?, ?, ?, ?, ?)')
            ->execute(['PRICE-NO-COST', 'Producto sin compra', 8, 3, 50]);
        saveEntity($pdo, 'combo', [
            'name' => 'Combo sin costo completo',
            'sale_price_usd' => '10',
            'fiado_price_usd' => '9',
            'items' => [
                ['product_name' => 'Producto sin compra', 'quantity' => '1'],
                ['product_name' => 'Arroz pricing', 'quantity' => '1'],
            ],
        ]);
        saveEntity($pdo, 'client', ['nickname' => 'Cliente sin costo', 'pricing_mode' => 'normal']);
        $noCostFiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente sin costo',
            'fiado_date' => '2026-12-05',
            'items' => [
                ['item_type' => 'product', 'product_id' => 'Producto sin compra', 'quantity' => '1', 'unit_price_usd' => '2'],
                ['item_type' => 'combo', 'product_id' => 'Combo sin costo completo', 'quantity' => '1', 'unit_price_usd' => '3'],
            ],
        ]);
        saveEntity($pdo, 'client', [
            'original_nickname' => 'Cliente sin costo',
            'nickname' => 'Cliente sin costo',
            'pricing_mode' => 'compra',
        ]);
        $assertNear((float)$pdo->query('SELECT product_fiado_price_usd FROM fiado_products WHERE fiado_id = ' . $noCostFiadoId)->fetchColumn(), 8, 'El producto sin compra debe usar el precio de venta al recalcular el fiado');
        $assertNear((float)$pdo->query('SELECT combo_fiado_price_usd FROM fiado_combos WHERE fiado_id = ' . $noCostFiadoId)->fetchColumn(), 9.5, 'El combo debe usar el precio de venta como respaldo solo para componentes sin compra');
        $assertNear((float)$pdo->query("SELECT pricing_mode = 'compra' FROM clients WHERE nickname = 'Cliente sin costo'")->fetchColumn(), 1, 'La modalidad compra debe guardarse aunque algún producto use el respaldo');

        $noCostSaleId = saveSale($pdo, [
            'sale_date' => '2026-12-05',
            'client_id' => 'Cliente sin costo',
            'items' => [
                ['item_type' => 'product', 'product_id' => 'Producto sin compra', 'quantity' => '1', 'unit_price_usd' => '99'],
                ['item_type' => 'combo', 'product_id' => 'Combo sin costo completo', 'quantity' => '1', 'unit_price_usd' => '99'],
            ],
            'payments' => [['amount' => '17.5', 'currency' => 'USD']],
        ]);
        $assertNear((float)$pdo->query('SELECT unit_price_usd FROM sale_products WHERE sale_id = ' . $noCostSaleId)->fetchColumn(), 8, 'Una venta en modalidad compra debe usar el precio de venta si no hay costo registrado');
        $assertNear((float)$pdo->query('SELECT unit_price_usd FROM sale_combos WHERE sale_id = ' . $noCostSaleId)->fetchColumn(), 9.5, 'Una venta de combo debe respaldar con precio de venta los componentes sin compras');
        $noCostNewFiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente sin costo',
            'fiado_date' => '2026-12-05',
            'items' => [
                ['item_type' => 'product', 'product_id' => 'Producto sin compra', 'quantity' => '1', 'unit_price_usd' => '99'],
                ['item_type' => 'combo', 'product_id' => 'Combo sin costo completo', 'quantity' => '1', 'unit_price_usd' => '99'],
            ],
        ]);
        $assertNear((float)$pdo->query('SELECT product_fiado_price_usd FROM fiado_products WHERE fiado_id = ' . $noCostNewFiadoId)->fetchColumn(), 8, 'Un fiado nuevo en modalidad compra debe usar el precio de venta como respaldo');
        $assertNear((float)$pdo->query('SELECT combo_fiado_price_usd FROM fiado_combos WHERE fiado_id = ' . $noCostNewFiadoId)->fetchColumn(), 9.5, 'Un fiado nuevo debe calcular los combos con respaldo de precio de venta por componente');

        $assertRejected(static fn() => saveEntity($pdo, 'client', [
            'original_nickname' => 'Cliente normal',
            'nickname' => 'Cliente normal',
            'pricing_mode' => 'inventado',
        ]), 'La API debe rechazar modalidades de precios desconocidas.');

        fwrite(STDOUT, "client-pricing-mode-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';