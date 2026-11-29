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
        foreach (['Leche', 'Queso'] as $requiredProduct) {
            try {
                deleteEntity($pdo, 'product', $requiredProduct);
                throw new RuntimeException("No debe poder eliminarse el producto permanente {$requiredProduct}.");
            } catch (ApiException) {
            }
        }
        try {
            saveEntity($pdo, 'product', [
                'original_name' => 'Queso',
                'name' => 'Queso fresco',
                'sale_price_usd' => '2,50',
                'fiado_price_usd' => '2,25',
            ]);
            throw new RuntimeException('No debe poder renombrarse el producto permanente Queso.');
        } catch (ApiException) {
        }
        $updatedCheeseName = saveEntity($pdo, 'product', [
            'original_name' => 'Queso',
            'name' => 'Queso',
            'sale_price_usd' => '3,75',
            'fiado_price_usd' => '3,25',
        ]);
        $cheese = array_values(array_filter(
            dashboardData($pdo)['products'],
            static fn(array $item): bool => $item['name'] === 'Queso'
        ))[0] ?? null;
        if ($updatedCheeseName !== 'Queso' || !$cheese || abs((float)$cheese['sale_price_usd'] - 3.75) > 0.0001
            || abs((float)$cheese['fiado_price_usd'] - 3.25) > 0.0001) {
            throw new RuntimeException('Deben poder actualizarse por separado los precios de venta y fiado de Queso.');
        }
        $productName = saveEntity($pdo, 'product', [
            'name' => 'Producto editable de prueba',
            'category' => 'Abarrotes',
            'sale_price_usd' => '1,25',
            'fiado_price_usd' => '1,10',
            'initial_stock' => '5,5',
        ]);
        if ($productName !== 'Producto editable de prueba' || abs(availableProductStock($pdo, $productName) - 5.5) > 0.0001) {
            throw new RuntimeException('El producto nuevo debe guardar sus existencias iniciales.');
        }
        $categorizedProduct = array_values(array_filter(
            dashboardData($pdo)['products'],
            static fn(array $item): bool => $item['name'] === $productName
        ))[0] ?? null;
        if (($categorizedProduct['category'] ?? null) !== 'Abarrotes') {
            throw new RuntimeException('La categoría opcional del producto debe guardarse y aparecer en los datos del listado.');
        }
        $zeroStockName = saveEntity($pdo, 'product', [
            'name' => 'Arroz',
            'sale_price_usd' => '1,00',
            'fiado_price_usd' => '0,90',
        ]);
        if (availableProductStock($pdo, $zeroStockName) !== 0.0) {
            throw new RuntimeException('El producto debe iniciar con cero existencias si no se indica cantidad.');
        }
        $zeroStockProduct = array_values(array_filter(
            dashboardData($pdo)['products'],
            static fn(array $item): bool => $item['name'] === $zeroStockName
        ))[0] ?? null;
        if (!$zeroStockProduct || (int)$zeroStockProduct['can_delete'] !== 1 || ($zeroStockProduct['category'] ?? null) !== '') {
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
            'sale_price_usd' => '2,00',
            'fiado_price_usd' => '1,75',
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
                'sale_price_usd' => '1,00',
                'fiado_price_usd' => '0,90',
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
                'sale_price_usd' => '1.50',
                'fiado_price_usd' => '1.25',
                'quantity' => '3',
                'subtotal' => '6',
                'currency' => 'USD',
            ]],
        ]);
        $pdo->prepare('INSERT INTO productions(product_name, date, quantity, cost, currency, exchange_rate) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$productName, '2026-11-27', 2, 4, 'USD', 0]);
        $productionId = (int)$pdo->lastInsertId();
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
            'name' => 'Producto editable renombrado',
            'category' => 'Limpieza',
            'sale_price_usd' => '2,50',
            'fiado_price_usd' => '2,00',
            'initial_stock' => '100',
        ]);
        if ($renamedProduct !== 'Producto editable renombrado') {
            throw new RuntimeException('La edición debe devolver el nombre actualizado.');
        }

        foreach ([
            ['SELECT product_name FROM purchase_items WHERE purchase_id = ?', $purchaseId],
            ['SELECT product_name FROM productions WHERE id = ?', $productionId],
            ['SELECT product_name FROM fiado_items WHERE fiado_id = ?', $fiadoId],
        ] as [$query, $id]) {
            $reference = $pdo->prepare($query);
            $reference->execute([$id]);
            if ($reference->fetchColumn() !== 'Producto editable renombrado') {
                throw new RuntimeException('Renombrar el producto debe conservar sus referencias históricas.');
            }
        }

        $product = array_values(array_filter(
            dashboardData($pdo)['products'],
            static fn(array $item): bool => $item['name'] === 'Producto editable renombrado'
        ))[0] ?? null;
        if (!$product || abs((float)$product['sale_price_usd'] - 2.5) > 0.0001
            || abs((float)$product['fiado_price_usd'] - 2.0) > 0.0001
            || abs((float)$product['stock'] - 9.5) > 0.0001 || (int)$product['can_delete'] !== 0 || $product['category'] !== 'Limpieza') {
            throw new RuntimeException('La edición debe guardar ambos precios y la categoría y conservar el stock inicial y el calculado.');
        }
        try {
            deleteEntity($pdo, 'product', 'Producto editable renombrado');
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