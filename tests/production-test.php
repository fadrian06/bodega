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
        $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)')->execute(['Proveedor de prueba', 'J-12345678-9']);
        $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute(['Cliente de prueba']);
        $purchaseId = savePurchase($pdo, [
            'id' => 'PRODUCTION-TEST-PURCHASE',
            'supplier_id' => 'J-12345678-9',
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => 'Harina',
                'price_usd' => '4',
                'quantity' => '5',
                'subtotal' => '10',
                'currency' => 'USD',
            ]],
        ]);
        $purchaseItem = $pdo->prepare('SELECT product_name FROM purchase_items WHERE purchase_id = ?');
        $purchaseItem->execute([$purchaseId]);
        $productId = (string)$purchaseItem->fetchColumn();

        $productionId = saveProduction($pdo, [
            'product_id' => (string)$productId,
            'production_date' => '2026-11-27',
            'quantity' => '10,0',
            'cost_amount' => '100,0',
            'currency' => 'BS',
            'exchange_rate' => '50,0',
            'note' => 'Lote de prueba',
        ]);
        $data = dashboardData($pdo);
        $production = array_values(array_filter($data['productions'], static fn(array $item): bool => (int)$item['id'] === $productionId))[0] ?? null;
        $product = array_values(array_filter($data['products'], static fn(array $item): bool => $item['id'] === $productId))[0] ?? null;
        if (!$production || !$product) {
            throw new RuntimeException('No se encontró la producción o el producto registrado.');
        }

        $assertNear = static function (float $actual, float $expected, string $field): void {
            if (abs($actual - $expected) > 0.0001) {
                throw new RuntimeException("{$field}: esperado {$expected}, recibido {$actual}.");
            }
        };
        $assertNear((float)$production['total_cost_usd'], 2, 'Costo total convertido');
        $assertNear((float)$production['unit_cost_usd'], 0.2, 'Costo unitario');
        $assertNear((float)$product['stock'], 15, 'Existencias con producción');
        $assertNear((float)$product['average_cost_usd'], 0.8, 'Costo promedio ponderado');

        $newProductProductionId = saveProduction($pdo, [
            'product_id' => '0',
            'product_name' => 'Queso',
            'production_date' => '2026-11-27',
            'quantity' => '4',
            'cost_amount' => '8',
            'currency' => 'USD',
            'exchange_rate' => '',
        ]);
        $data = dashboardData($pdo);
        $newProduct = array_values(array_filter($data['products'], static fn(array $item): bool => $item['name'] === 'Queso'))[0] ?? null;
        if (!$newProduct || $newProduct['id'] !== 'Queso') {
            throw new RuntimeException('La producción no creó el producto nuevo.');
        }
        $assertNear((float)$newProduct['stock'], 4, 'Existencias del producto creado desde Producción');
        $newProduction = array_values(array_filter($data['productions'], static fn(array $item): bool => (int)$item['id'] === $newProductProductionId))[0] ?? null;
        $assertNear((float)$newProduction['unit_cost_usd'], 2, 'Costo unitario del producto creado');

        $fiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente de prueba',
            'fiado_date' => '2026-11-27',
            'items' => [[
                'product_id' => $productId,
                'quantity' => '12',
                'unit_price_usd' => '3',
            ]],
        ]);
        $assertNear(availableProductStock($pdo, $productId), 3, 'Stock luego de registrar fiados');

        foreach ([
            static fn() => saveProduction($pdo, [
                'id' => $productionId,
                'product_id' => $productId,
                'production_date' => '2026-11-27',
                'quantity' => '2',
                'cost_amount' => '100',
                'currency' => 'BS',
                'exchange_rate' => '50',
            ]),
            static fn() => deleteEntity($pdo, 'production', $productionId),
        ] as $unsafeChange) {
            try {
                $unsafeChange();
                throw new RuntimeException('Se permitió reducir la producción por debajo de las unidades fiadas.');
            } catch (ApiException $error) {
                if (!str_contains($error->getMessage(), 'fiad')) {
                    throw $error;
                }
            }
        }
        $assertNear(availableProductStock($pdo, $productId), 3, 'Stock conservado al rechazar cambios inseguros');

        deleteEntity($pdo, 'fiado', $fiadoId);
        deleteEntity($pdo, 'production', $productionId);
        $assertNear(availableProductStock($pdo, $productId), 5, 'Stock luego de eliminar producción');

        try {
            saveProduction($pdo, [
                'product_id' => $productId,
                'production_date' => '2026-11-27',
                'quantity' => '1',
                'cost_amount' => '100',
                'currency' => 'BS',
                'exchange_rate' => '',
            ]);
            throw new RuntimeException('Se aceptó un costo en bolívares sin tasa de cambio.');
        } catch (ApiException $error) {
            if (!str_contains($error->getMessage(), 'tasa')) {
                throw $error;
            }
        }

        fwrite(STDOUT, "production-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';