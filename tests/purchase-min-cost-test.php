<?php
declare(strict_types=1);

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
        $suppliers = [
            'J-MIN-COST-1' => 'Proveedor mínimo A',
            'J-MIN-COST-2' => 'Proveedor mínimo B',
            'J-MIN-COST-3' => 'Proveedor mínimo C',
        ];
        $supplierInsert = $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)');
        foreach ($suppliers as $rif => $name) {
            $supplierInsert->execute([$name, $rif]);
        }

        $productInsert = $pdo->prepare('INSERT INTO products(code, name, official_name, sale_price_usd, fiado_price_usd) VALUES (?, ?, ?, 1, 1)');
        $products = [
            'Producto mismo proveedor',
            'Producto varios proveedores',
            'Producto varias compras y monedas',
            'Producto solo inventario inicial',
            'Producto empate por identificador',
            'Producto empate por hora',
            'Producto empate por fecha',
            'Producto con compra directa y combo',
            'Producto comprado solo en combo',
        ];
        foreach ($products as $index => $name) {
            $productInsert->execute(['MIN-COST-' . $index, $name, $name]);
        }
        $pdo->prepare('INSERT INTO product_opening_stocks(product_name, quantity) VALUES (?, ?)')
            ->execute(['Producto solo inventario inicial', 3.75]);

        $recordPurchase = static function (
            string $id,
            string $supplierRif,
            string $date,
            string $time,
            float $rate,
            string $description,
            string $quantity,
            string $subtotal,
            string $currency
        ) use ($pdo): void {
            savePurchase($pdo, [
                'id' => $id,
                'supplier_id' => $supplierRif,
                'purchase_date' => $date,
                'purchase_time' => $time,
                'exchange_rate' => (string)$rate,
                'items' => [[
                    'description' => $description,
                    'sale_price_usd' => '1',
                    'fiado_price_usd' => '1',
                    'quantity' => $quantity,
                    'subtotal' => $subtotal,
                    'currency' => $currency,
                ]],
            ]);
        };

        $recordPurchase('SAME-SUPPLIER-OLD', 'J-MIN-COST-1', '2026-10-01', '08:00', 100, 'Producto mismo proveedor', '2', '12', 'USD');
        $recordPurchase('SAME-SUPPLIER-NEW', 'J-MIN-COST-1', '2026-10-02', '08:00', 100, 'Producto mismo proveedor', '3', '9', 'USD');

        $recordPurchase('MULTI-SUPPLIER-A', 'J-MIN-COST-1', '2026-10-01', '08:00', 100, 'Producto varios proveedores', '2', '12', 'USD');
        $recordPurchase('MULTI-SUPPLIER-B', 'J-MIN-COST-2', '2026-10-02', '08:00', 100, 'Producto varios proveedores', '3', '6', 'USD');

        $recordPurchase('CURRENCY-USD', 'J-MIN-COST-1', '2026-10-01', '08:00', 100, 'Producto varias compras y monedas', '2', '12', 'USD');
        $recordPurchase('CURRENCY-BS-WINNER', 'J-MIN-COST-2', '2026-10-02', '08:00', 200, 'Producto varias compras y monedas', '2', '1200', 'BS');
        $recordPurchase('CURRENCY-BS-OTHER-RATE', 'J-MIN-COST-3', '2026-10-03', '08:00', 500, 'Producto varias compras y monedas', '2', '3500', 'BS');

        $recordPurchase('TIE-ID-A', 'J-MIN-COST-1', '2026-10-01', '10:00', 100, 'Producto empate por identificador', '1', '2', 'USD');
        $recordPurchase('TIE-ID-Z', 'J-MIN-COST-2', '2026-10-01', '10:00', 100, 'Producto empate por identificador', '1', '2', 'USD');
        $recordPurchase('TIE-TIME-Z', 'J-MIN-COST-1', '2026-10-01', '09:00', 100, 'Producto empate por hora', '1', '2', 'USD');
        $recordPurchase('TIE-TIME-A', 'J-MIN-COST-2', '2026-10-01', '10:00', 100, 'Producto empate por hora', '1', '2', 'USD');
        $recordPurchase('TIE-DATE-Z', 'J-MIN-COST-2', '2026-10-01', '23:00', 100, 'Producto empate por fecha', '1', '2', 'USD');
        $recordPurchase('TIE-DATE-A', 'J-MIN-COST-1', '2026-10-02', '00:01', 100, 'Producto empate por fecha', '1', '2', 'USD');

        $recordPurchase('DIRECT-COST', 'J-MIN-COST-1', '2026-10-01', '08:00', 100, 'Producto con compra directa y combo', '1', '5', 'USD');
        saveCombo($pdo, [
            'name' => 'Combo excluido del costo mínimo',
            'sale_price_usd' => '2',
            'fiado_price_usd' => '2',
            'items' => [['product_name' => 'Producto con compra directa y combo', 'quantity' => '1']],
        ]);
        $recordPurchase('COMBO-DERIVED-COST', 'J-MIN-COST-2', '2026-10-02', '08:00', 100, 'Combo excluido del costo mínimo', '1', '0.10', 'USD');
        saveCombo($pdo, [
            'name' => 'Bulto de doce unidades',
            'sale_price_usd' => '40',
            'fiado_price_usd' => '40',
            'items' => [['product_name' => 'Producto comprado solo en combo', 'quantity' => '12']],
        ]);
        $recordPurchase('COMBO-ONLY-COST', 'J-MIN-COST-3', '2026-10-03', '08:00', 200, 'Bulto de doce unidades', '1', '33', 'USD');

        $catalogProducts = dashboardData($pdo)['products'];
        $productByName = static function (string $name) use ($catalogProducts): ?array {
            foreach ($catalogProducts as $product) {
                if ($product['id'] === $name) {
                    return $product;
                }
            }
            return null;
        };
        $assertNear = static function (array $product, string $field, float $expected): void {
            if (!array_key_exists($field, $product) || abs((float)$product[$field] - $expected) > 0.0001) {
                throw new RuntimeException("{$field}: esperado {$expected}, recibido " . (string)($product[$field] ?? 'nulo') . '.');
            }
        };
        $assertWinner = static function (string $name, float $cost, string $supplier, string $currency, float $rate) use ($productByName, $assertNear): array {
            $product = $productByName($name);
            if (!$product) {
                throw new RuntimeException("No se encontró el producto {$name} en el catálogo.");
            }
            $assertNear($product, 'lowest_purchase_cost_usd', $cost);
            if (($product['lowest_purchase_supplier_name'] ?? null) !== $supplier
                || ($product['lowest_purchase_currency'] ?? null) !== $currency) {
                throw new RuntimeException("El proveedor o moneda ganadora es incorrecto para {$name}.");
            }
            $assertNear($product, 'lowest_purchase_exchange_rate', $rate);
            return $product;
        };

        $assertWinner('Producto mismo proveedor', 3, 'Proveedor mínimo A', 'USD', 100);
        $assertWinner('Producto varios proveedores', 2, 'Proveedor mínimo B', 'USD', 100);
        $assertWinner('Producto varias compras y monedas', 3, 'Proveedor mínimo B', 'BS', 200);
        $assertWinner('Producto empate por identificador', 2, 'Proveedor mínimo B', 'USD', 100);
        $assertWinner('Producto empate por hora', 2, 'Proveedor mínimo B', 'USD', 100);
        $assertWinner('Producto empate por fecha', 2, 'Proveedor mínimo A', 'USD', 100);
        $comboWinner = $assertWinner('Producto con compra directa y combo', 0.1, 'Proveedor mínimo B', 'USD', 100);
        if (($comboWinner['lowest_purchase_combo_name'] ?? null) !== 'Combo excluido del costo mínimo') {
            throw new RuntimeException('El costo mínimo derivado de un combo debe identificar el combo de origen.');
        }
        $comboOnlyWinner = $assertWinner('Producto comprado solo en combo', 2.75, 'Proveedor mínimo C', 'USD', 200);
        if (($comboOnlyWinner['lowest_purchase_combo_name'] ?? null) !== 'Bulto de doce unidades') {
            throw new RuntimeException('El producto comprado solo en combo debe indicar el combo que originó su costo mínimo.');
        }
        $directWinner = $assertWinner('Producto mismo proveedor', 3, 'Proveedor mínimo A', 'USD', 100);
        if (($directWinner['lowest_purchase_combo_name'] ?? null) !== null) {
            throw new RuntimeException('Una compra directa no debe atribuirse a un combo.');
        }

        $openingStockProduct = $productByName('Producto solo inventario inicial');
        if (!$openingStockProduct
            || abs((float)$openingStockProduct['stock'] - 3.75) > 0.0001
            || ($openingStockProduct['lowest_purchase_cost_usd'] ?? null) !== null
            || ($openingStockProduct['lowest_purchase_supplier_name'] ?? null) !== null
            || ($openingStockProduct['lowest_purchase_currency'] ?? null) !== null
            || ($openingStockProduct['lowest_purchase_exchange_rate'] ?? null) !== null) {
            throw new RuntimeException('El inventario inicial debe conservar su cantidad sin atribuir costo, proveedor ni tasa.');
        }

        fwrite(STDOUT, "purchase-min-cost-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';