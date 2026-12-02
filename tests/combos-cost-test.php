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
        $assertNear = static function (float $actual, float $expected, string $field): void {
            if (abs($actual - $expected) > 0.0001) {
                throw new RuntimeException("{$field}: esperado {$expected}, recibido {$actual}.");
            }
        };

        $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)')->execute(['Proveedor costo combos', 'J-COMBO-COST-1']);
        foreach (['Materia prima A', 'Materia prima B', 'Sin compras'] as $index => $name) {
            $pdo->prepare('INSERT INTO products(code, name, official_name, sale_price_usd, fiado_price_usd) VALUES (?, ?, ?, 5, 4)')->execute(['COST-PROD-' . $index, $name, $name]);
        }

        foreach ([
            ['COMBO-COST-A-LOW', 'Materia prima A', '10', '20'],
            ['COMBO-COST-A-HIGH', 'Materia prima A', '5', '20'],
            ['COMBO-COST-B', 'Materia prima B', '10', '15'],
        ] as [$id, $product, $quantity, $subtotal]) {
            savePurchase($pdo, [
                'id' => $id,
                'supplier_id' => 'J-COMBO-COST-1',
                'purchase_date' => '2026-11-30',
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
        $assertNear((float)($costedCombo['highest_purchase_cost_usd'] ?? 0), 12.5, 'Costo de componentes usando el mayor costo unitario de compra');
        $assertNear((float)($unpricedCombo['highest_purchase_cost_usd'] ?? 0), 0, 'Costo del combo sin compras');

        fwrite(STDOUT, "combos-cost-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';