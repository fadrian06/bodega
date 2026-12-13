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
        $assertNear = static function (float $actual, float $expected, string $field): void {
            if (abs($actual - $expected) > 0.0001) {
                throw new RuntimeException("{$field}: esperado {$expected}, recibido {$actual}.");
            }
        };

        $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)')->execute(['Proveedor costo combos', 'J-COMBO-COST-1']);
        $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)')->execute(['Proveedor mínimo combo', 'J-COMBO-COST-2']);
        foreach (['Materia prima A', 'Materia prima B', 'Sin compras'] as $index => $name) {
            $pdo->prepare('INSERT INTO products(code, name, official_name, sale_price_usd, fiado_price_usd) VALUES (?, ?, ?, 5, 4)')->execute(['COST-PROD-' . $index, $name, $name]);
        }

        foreach ([
            ['COMBO-COST-A-LOW', 'Materia prima A', '10', '20', '2026-11-30'],
            ['COMBO-COST-A-HIGH', 'Materia prima A', '5', '20', '2026-11-28'],
            ['COMBO-COST-B', 'Materia prima B', '10', '15', '2026-11-29'],
        ] as [$id, $product, $quantity, $subtotal, $purchaseDate]) {
            savePurchase($pdo, [
                'id' => $id,
                'supplier_id' => 'J-COMBO-COST-1',
                'purchase_date' => $purchaseDate,
                'items' => [[
                    'description' => $product,
                    'sale_price_usd' => '5',
                    'fiado_price_usd' => '4',
                    'quantity' => $quantity,
                    'subtotal' => $subtotal,
                    'currency' => 'USD',
                ]],
            ]);
        }

        saveCombo($pdo, [
            'name' => 'Combo con costo',
            'sale_price_usd' => '20',
            'fiado_price_usd' => '18',
            'items' => [
                ['product_name' => 'Materia prima A', 'quantity' => '2'],
                ['product_name' => 'Materia prima B', 'quantity' => '3'],
            ],
        ]);
        saveCombo($pdo, [
            'name' => 'Combo sin costo',
            'sale_price_usd' => '10',
            'fiado_price_usd' => '9',
            'items' => [['product_name' => 'Sin compras', 'quantity' => '1']],
        ]);

        $combos = dashboardData($pdo)['combos'];
        $costedCombo = array_values(array_filter($combos, static fn(array $combo): bool => $combo['name'] === 'Combo con costo'))[0] ?? null;
        $unpricedCombo = array_values(array_filter($combos, static fn(array $combo): bool => $combo['name'] === 'Combo sin costo'))[0] ?? null;
        if (!$costedCombo || !$unpricedCombo) {
            throw new RuntimeException('Los combos deben incluirse en los datos de la aplicación.');
        }
        $assertNear((float)($costedCombo['estimated_cost_usd'] ?? 0), 8.5, 'Costo de componentes usando la compra más reciente');
        $assertNear((float)($unpricedCombo['estimated_cost_usd'] ?? 0), 5, 'Costo del componente sin compras basado en su precio de venta');
        if (($costedCombo['lowest_purchase_cost_usd'] ?? null) !== null
            || ($costedCombo['lowest_purchase_supplier_name'] ?? null) !== null
            || ($unpricedCombo['lowest_purchase_cost_usd'] ?? null) !== null) {
            throw new RuntimeException('Los costos de los componentes no deben presentarse como compras directas del combo.');
        }

        foreach ([
            ['COMBO-DIRECT-USD', 'J-COMBO-COST-1', '2026-11-27', '08:00', '100', '2', '20', 'USD'],
            ['COMBO-DIRECT-BS', 'J-COMBO-COST-2', '2026-11-28', '08:00', '200', '2', '200', 'BS'],
        ] as [$id, $supplier, $date, $time, $rate, $quantity, $subtotal, $currency]) {
            savePurchase($pdo, [
                'id' => $id,
                'supplier_id' => $supplier,
                'purchase_date' => $date,
                'purchase_time' => $time,
                'exchange_rate' => $rate,
                'items' => [[
                    'description' => 'Combo con costo',
                    'sale_price_usd' => '20',
                    'fiado_price_usd' => '18',
                    'quantity' => $quantity,
                    'subtotal' => $subtotal,
                    'currency' => $currency,
                ]],
            ]);
        }

        $allocatedCosts = $pdo->prepare('SELECT product_name, subtotal FROM purchase_items WHERE purchase_id = ? AND combo_item_id IS NOT NULL');
        $allocatedCosts->execute(['COMBO-DIRECT-USD']);
        $allocations = array_column($allocatedCosts->fetchAll(PDO::FETCH_ASSOC), 'subtotal', 'product_name');
        $assertNear((float)($allocations['Materia prima A'] ?? 0), 20 * 8 / 17, 'Distribución del costo de compra ponderada por la compra más reciente del componente A');
        $assertNear((float)($allocations['Materia prima B'] ?? 0), 20 * 9 / 17, 'Distribución del costo de compra ponderada por la compra más reciente del componente B');

        $purchasedCombo = array_values(array_filter(dashboardData($pdo)['combos'], static fn(array $combo): bool => $combo['name'] === 'Combo con costo'))[0] ?? null;
        if (!$purchasedCombo) {
            throw new RuntimeException('El combo comprado debe seguir apareciendo en los datos de la aplicación.');
        }
        $assertNear((float)($purchasedCombo['lowest_purchase_cost_usd'] ?? 0), 0.5, 'Costo mínimo unitario real de compra del combo convertido de Bs a USD');
        if (($purchasedCombo['lowest_purchase_supplier_name'] ?? null) !== 'Proveedor mínimo combo'
            || ($purchasedCombo['lowest_purchase_currency'] ?? null) !== 'BS') {
            throw new RuntimeException('El costo mínimo del combo debe identificar al proveedor y la moneda de la compra ganadora.');
        }
        $assertNear((float)($purchasedCombo['lowest_purchase_exchange_rate'] ?? 0), 200, 'Tasa histórica de la compra ganadora del combo');

        fwrite(STDOUT, "combos-cost-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';