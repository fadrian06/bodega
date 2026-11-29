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
        $productName = saveEntity($pdo, 'product', [
            'name' => 'Queso',
            'price_usd' => '1,25',
            'initial_stock' => '5,5',
        ]);
        if ($productName !== 'Queso' || abs(availableProductStock($pdo, $productName) - 5.5) > 0.0001) {
            throw new RuntimeException('El producto nuevo debe guardar sus existencias iniciales.');
        }
        $zeroStockName = saveEntity($pdo, 'product', [
            'name' => 'Arroz',
            'price_usd' => '1,00',
        ]);
        if (availableProductStock($pdo, $zeroStockName) !== 0.0) {
            throw new RuntimeException('El producto debe iniciar con cero existencias si no se indica cantidad.');
        }
        $zeroStockProduct = array_values(array_filter(
            dashboardData($pdo)['products'],
            static fn(array $item): bool => $item['name'] === $zeroStockName
        ))[0] ?? null;
        if (!$zeroStockProduct || (int)$zeroStockProduct['can_delete'] !== 1) {
            throw new RuntimeException('Un producto sin existencias iniciales ni movimientos debe poder eliminarse.');
        }
        deleteEntity($pdo, 'product', $zeroStockName);
        $productLookup = $pdo->prepare('SELECT 1 FROM products WHERE name = ?');
        $productLookup->execute([$zeroStockName]);
        if ($productLookup->fetchColumn() !== false) {
            throw new RuntimeException('Debe poder eliminarse un producto sin referencias ni existencias.');
        }
        $openingStockOnlyName = saveEntity($pdo, 'product', [
            'name' => 'Producto con stock inicial',
            'price_usd' => '2,00',
            'initial_stock' => '1',
        ]);
        $openingStockOnly = array_values(array_filter(
            dashboardData($pdo)['products'],
            static fn(array $item): bool => $item['name'] === $openingStockOnlyName
        ))[0] ?? null;
        if (!$openingStockOnly || (int)$openingStockOnly['can_delete'] !== 0) {
            throw new RuntimeException('El stock inicial debe impedir que se elimine un producto sin movimientos.');
        }
        try {
            deleteEntity($pdo, 'product', $openingStockOnlyName);
            throw new RuntimeException('No debe permitirse eliminar un producto con existencias iniciales.');
        } catch (ApiException) {
        }
        try {
            saveEntity($pdo, 'product', [
                'name' => 'Producto inválido',
                'price_usd' => '1,00',
                'initial_stock' => '-1',
            ]);
            throw new RuntimeException('No debe aceptarse una cantidad inicial negativa.');
        } catch (ApiException) {
        }

        $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)')->execute(['Proveedor de prueba', 'J-12345678-9']);
        $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute(['Cliente de prueba']);
        $purchaseId = savePurchase($pdo, [
            'id' => 'PRODUCT-TEST-PURCHASE',
            'supplier_id' => 'J-12345678-9',
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => $productName,
                'price_usd' => '1.25',
                'quantity' => '3',
                'subtotal' => '6',
                'currency' => 'USD',
            ]],
        ]);
        $productionId = saveProduction($pdo, [
            'product_id' => $productName,
            'production_date' => '2026-11-27',
            'quantity' => '2',
            'cost_amount' => '4',
            'currency' => 'USD',
            'exchange_rate' => '',
        ]);
        $fiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente de prueba',
            'fiado_date' => '2026-11-27',
            'items' => [[
                'product_id' => $productName,
                'quantity' => '1',
                'unit_price_usd' => '1.25',
            ]],
        ]);

        $renamedProduct = saveEntity($pdo, 'product', [
            'original_name' => $productName,
            'name' => 'Queso fresco',
            'price_usd' => '2,50',
            'initial_stock' => '100',
        ]);
        if ($renamedProduct !== 'Queso fresco') {
            throw new RuntimeException('La edición debe devolver el nombre actualizado.');
        }

        foreach ([
            ['SELECT product_name FROM purchase_items WHERE purchase_id = ?', $purchaseId],
            ['SELECT product_name FROM productions WHERE id = ?', $productionId],
            ['SELECT product_name FROM fiado_items WHERE fiado_id = ?', $fiadoId],
        ] as [$query, $id]) {
            $reference = $pdo->prepare($query);
            $reference->execute([$id]);
            if ($reference->fetchColumn() !== 'Queso fresco') {
                throw new RuntimeException('Renombrar el producto debe conservar sus referencias históricas.');
            }
        }

        $product = array_values(array_filter(
            dashboardData($pdo)['products'],
            static fn(array $item): bool => $item['name'] === 'Queso fresco'
        ))[0] ?? null;
        if (!$product || abs((float)$product['price_usd'] - 2.5) > 0.0001 || abs((float)$product['stock'] - 9.5) > 0.0001 || (int)$product['can_delete'] !== 0) {
            throw new RuntimeException('La edición debe guardar el precio y conservar el stock inicial y el calculado.');
        }
        try {
            deleteEntity($pdo, 'product', 'Queso fresco');
            throw new RuntimeException('No debe permitirse eliminar un producto con existencias iniciales o movimientos.');
        } catch (ApiException) {
        }

        fwrite(STDOUT, "products-crud-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';