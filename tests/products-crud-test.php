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
        saveEntity($pdo, 'category', ['name' => 'Abarrotes', 'is_active' => '1']);
        saveEntity($pdo, 'category', ['name' => 'Limpieza', 'is_active' => '1']);
        $productName = saveEntity($pdo, 'product', [
            'name' => 'Producto editable de prueba',
            'brand' => 'Marca de prueba',
            'presentation' => '140 GR',
            'aliases' => 'Nombre de compra, Nombre alternativo, Otro nombre',
            'category_name' => 'Abarrotes',
            'sale_price_usd' => '1,25',
            'fiado_price_usd' => '1,10',
            'initial_stock' => '5,5',
        ]);
        if ($productName !== 'Producto editable de prueba' || abs(availableProductStock($pdo, $productName) - 5.5) > 0.0001) {
            throw new RuntimeException('El producto nuevo debe guardar sus existencias iniciales.');
        }
        $generatedCode = $pdo->query("SELECT code FROM products WHERE name = 'Producto editable de prueba'")->fetchColumn();
        if ($generatedCode !== 'PRODUCTO-EDITABLE-DE-PRUEBA') {
            throw new RuntimeException('El código opcional debe generarse a partir del nombre del producto.');
        }
        $categorizedProduct = array_values(array_filter(
            dashboardData($pdo)['products'],
            static fn(array $item): bool => $item['name'] === $productName
        ))[0] ?? null;
        if (($categorizedProduct['category'] ?? null) !== 'Abarrotes') {
            throw new RuntimeException('La categoría opcional del producto debe guardarse y aparecer en los datos del listado.');
        }
        if (($categorizedProduct['brand'] ?? null) !== 'Marca de prueba'
            || ($categorizedProduct['presentation'] ?? null) !== '140 GR'
            || ($categorizedProduct['aliases'] ?? null) !== ['Nombre de compra', 'Nombre alternativo', 'Otro nombre']) {
            throw new RuntimeException('La marca, presentación y alias deben guardarse y aparecer en los datos del listado.');
        }
        $variantKey = saveEntity($pdo, 'product', [
            'name' => 'Producto editable de prueba',
            'brand' => 'Marca variante',
            'presentation' => '1 KG',
            'sale_price_usd' => '1,25',
            'fiado_price_usd' => '1,10',
        ]);
        $sameOfficialName = array_values(array_filter(dashboardData($pdo)['products'], static fn(array $item): bool => $item['name'] === 'Producto editable de prueba'));
        $variantCodes = array_column($sameOfficialName, 'code');
        if (count($sameOfficialName) !== 2 || $variantKey === $productName
            || !in_array('PRODUCTO-EDITABLE-DE-PRUEBA-2', $variantCodes, true)
            || !in_array('PRODUCTO-EDITABLE-DE-PRUEBA', $variantCodes, true)) {
            throw new RuntimeException('El nombre oficial puede repetirse en variantes y cada producto mantiene su propio código.');
        }
        $unitProductName = saveEntity($pdo, 'product', [
            'name' => 'Producto por kilo',
            'sale_price_usd' => '4,00',
            'fiado_price_usd' => '3,50',
            'unit' => 'kg',
            'allow_decimals' => '0',
        ]);
        $unitProduct = array_values(array_filter(dashboardData($pdo)['products'], static fn(array $item): bool => $item['name'] === $unitProductName))[0] ?? null;
        if (($unitProduct['stock_unit'] ?? null) !== 'kg' || (int)($unitProduct['allow_decimals'] ?? 1) !== 0) {
            throw new RuntimeException('La unidad y la preferencia de decimales deben guardarse y aparecer en el catálogo.');
        }
        saveEntity($pdo, 'product', [
            'original_name' => $unitProductName,
            'name' => $unitProductName,
            'sale_price_usd' => '4,00',
            'fiado_price_usd' => '3,50',
            'unit' => 'l',
            'aliases' => 'Alias kilo',
        ]);
        $unitProduct = array_values(array_filter(dashboardData($pdo)['products'], static fn(array $item): bool => $item['name'] === $unitProductName))[0] ?? null;
        if (($unitProduct['stock_unit'] ?? null) !== 'l') {
            throw new RuntimeException('La unidad de medida debe poder cambiarse al editar el producto.');
        }
        try {
            saveEntity($pdo, 'product', [
                'name' => 'Producto con alias repetido',
                'aliases' => 'Alias kilo',
                'sale_price_usd' => '1',
                'fiado_price_usd' => '1',
            ]);
            throw new RuntimeException('No debe asignarse el mismo alias a varios productos.');
        } catch (ApiException) {
        }
        saveEntity($pdo, 'product', [
            'original_name' => $productName,
            'name' => $productName,
            'brand' => 'Marca actualizada',
            'presentation' => '1 KG',
            'aliases' => "Nombre alternativo\nNombre actualizado",
            'category_name' => 'Abarrotes',
            'sale_price_usd' => '1,25',
            'fiado_price_usd' => '1,10',
        ]);
        $updatedProduct = array_values(array_filter(dashboardData($pdo)['products'], static fn(array $item): bool => $item['name'] === $productName))[0] ?? null;
        if (($updatedProduct['brand'] ?? null) !== 'Marca actualizada'
            || ($updatedProduct['presentation'] ?? null) !== '1 KG'
            || ($updatedProduct['aliases'] ?? null) !== ['Nombre alternativo', 'Nombre actualizado']) {
            throw new RuntimeException('Los datos de marca, presentación y alias deben poder actualizarse.');
        }
        try {
            saveEntity($pdo, 'product', [
                'name' => 'Unidad inválida',
                'sale_price_usd' => '1',
                'fiado_price_usd' => '1',
                'unit' => 'box',
            ]);
            throw new RuntimeException('No debe aceptarse una unidad de medida no disponible.');
        } catch (ApiException) {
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
        if (!$zeroStockProduct || (int)$zeroStockProduct['can_delete'] !== 1 || $zeroStockProduct['category'] !== null) {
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
        if (!$openingStockOnly || (int)$openingStockOnly['can_delete'] !== 1) {
            throw new RuntimeException('Un producto con solo existencias iniciales debe poder eliminarse.');
        }
        saveEntity($pdo, 'product', [
            'original_name' => $openingStockOnlyName,
            'name' => $openingStockOnlyName,
            'sale_price_usd' => '2,00',
            'fiado_price_usd' => '1,75',
            'initial_stock' => '2,5',
        ]);
        if (abs(availableProductStock($pdo, $openingStockOnlyName) - 2.5) > 0.0001) {
            throw new RuntimeException('La cantidad disponible inicial debe poder actualizarse desde el producto.');
        }
        deleteEntity($pdo, 'product', $openingStockOnlyName);
        $openingStockLookup = $pdo->prepare('SELECT 1 FROM product_opening_stocks WHERE product_name = ?');
        $openingStockLookup->execute([$openingStockOnlyName]);
        if ($openingStockLookup->fetchColumn() !== false) {
            throw new RuntimeException('Al eliminar el producto también deben eliminarse sus existencias iniciales.');
        }
        saveEntity($pdo, 'combo', [
            'name' => $openingStockOnlyName,
            'sale_price_usd' => '2,00',
            'fiado_price_usd' => '1,75',
            'items' => [['product_name' => $productName, 'quantity' => '1']],
        ]);
        $comboLookup = $pdo->prepare('SELECT 1 FROM combos WHERE name = ?');
        $comboLookup->execute([$openingStockOnlyName]);
        if ($comboLookup->fetchColumn() === false) {
            throw new RuntimeException('El nombre del producto eliminado debe poder reutilizarse para crear un combo.');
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
        savePurchase($pdo, [
            'id' => 'PRODUCT-ALIAS-PURCHASE',
            'supplier_id' => 'J-12345678-9',
            'purchase_date' => '2026-11-27',
            'items' => [[
                'description' => 'Alias kilo',
                'sale_price_usd' => '1,25',
                'fiado_price_usd' => '1,10',
                'quantity' => '1',
                'subtotal' => '1',
                'currency' => 'USD',
            ]],
        ]);
        $aliasPurchaseProduct = $pdo->query("SELECT product_name FROM purchase_items WHERE purchase_id = 'PRODUCT-ALIAS-PURCHASE'")->fetchColumn();
        if ($aliasPurchaseProduct !== $unitProductName) {
            throw new RuntimeException('Registrar una compra usando un alias debe asociarla al producto original.');
        }
        savePurchase($pdo, [
            'id' => 'PRODUCT-GENERATED-CODE-PURCHASE',
            'supplier_id' => 'J-12345678-9',
            'purchase_date' => '2026-11-27',
            'items' => [[
                'description' => 'Descripción exacta de factura',
                'official_name' => 'Producto creado desde compra',
                'sale_price_usd' => '1,25',
                'fiado_price_usd' => '1,10',
                'quantity' => '1',
                'subtotal' => '1',
                'currency' => 'USD',
            ]],
        ]);
        $purchaseCreatedProduct = array_values(array_filter(
            dashboardData($pdo)['products'],
            static fn(array $item): bool => $item['name'] === 'Producto creado desde compra'
        ))[0] ?? null;
        $invoiceDescription = $pdo->query("SELECT purchase_name FROM purchase_items WHERE purchase_id = 'PRODUCT-GENERATED-CODE-PURCHASE'")->fetchColumn();
        if (($purchaseCreatedProduct['code'] ?? null) !== 'PRODUCTO-CREADO-DESDE-COMPRA'
            || !in_array('Descripción exacta de factura', $purchaseCreatedProduct['aliases'] ?? [], true)
            || $invoiceDescription !== 'Descripción exacta de factura') {
            throw new RuntimeException('Una compra debe generar el código del producto, añadir la descripción como alias y conservarla en la factura.');
        }
        $stockEditName = saveEntity($pdo, 'product', [
            'name' => 'Producto para editar stock inicial',
            'sale_price_usd' => '2,00',
            'fiado_price_usd' => '2,00',
            'initial_stock' => '1,5',
        ]);
        savePurchase($pdo, [
            'id' => 'PRODUCT-INITIAL-STOCK-PURCHASE',
            'supplier_id' => 'J-12345678-9',
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => $stockEditName,
                'sale_price_usd' => '2,00',
                'fiado_price_usd' => '2,00',
                'quantity' => '1',
                'subtotal' => '1',
                'currency' => 'USD',
            ]],
        ]);
        saveFiado($pdo, [
            'client_id' => 'Cliente de prueba',
            'fiado_date' => '2026-11-27',
            'items' => [['product_id' => $stockEditName, 'quantity' => '2.25', 'unit_price_usd' => '2']],
        ]);
        try {
            saveEntity($pdo, 'product', [
                'original_name' => $stockEditName,
                'name' => $stockEditName,
                'sale_price_usd' => '2,00',
                'fiado_price_usd' => '2,00',
                'initial_stock' => '0',
            ]);
            throw new RuntimeException('No debe reducirse el stock inicial y dejar existencias negativas.');
        } catch (ApiException) {
        }
        if (abs(availableProductStock($pdo, $stockEditName) - 0.25) > 0.0001) {
            throw new RuntimeException('Un cambio rechazado debe conservar el stock inicial anterior.');
        }
        saveEntity($pdo, 'product', [
            'original_name' => $stockEditName,
            'name' => $stockEditName,
            'sale_price_usd' => '2,00',
            'fiado_price_usd' => '2,00',
            'initial_stock' => '2',
        ]);
        if (abs(availableProductStock($pdo, $stockEditName) - 0.75) > 0.0001) {
            throw new RuntimeException('La cantidad inicial actualizada debe reflejarse en el inventario.');
        }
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
            'category_name' => 'Limpieza',
            'sale_price_usd' => '2,50',
            'fiado_price_usd' => '2,00',
            'initial_stock' => '5,5',
        ]);
        if ($renamedProduct !== $productName) {
            throw new RuntimeException('La edición debe conservar la clave estable del producto.');
        }

        foreach ([
            ['SELECT product_name FROM purchase_items WHERE purchase_id = ?', $purchaseId],
            ['SELECT product_name FROM productions WHERE id = ?', $productionId],
            ['SELECT product_name FROM fiado_items WHERE fiado_id = ?', $fiadoId],
        ] as [$query, $id]) {
            $reference = $pdo->prepare($query);
            $reference->execute([$id]);
            if ($reference->fetchColumn() !== $productName) {
                throw new RuntimeException('Renombrar el producto debe conservar las referencias internas estables de sus movimientos.');
            }
        }
        $renamedProductRow = $pdo->query("SELECT code, official_name FROM products WHERE name = " . $pdo->quote($productName))->fetch();
        if (!$renamedProductRow || $renamedProductRow['official_name'] !== 'Producto editable renombrado') {
            throw new RuntimeException('El nombre oficial actualizado debe cambiar sin alterar el código del producto.');
        }

        $product = array_values(array_filter(
            dashboardData($pdo)['products'],
            static fn(array $item): bool => $item['id'] === $productName
        ))[0] ?? null;
        if (!$product || abs((float)$product['sale_price_usd'] - 2.5) > 0.0001
            || abs((float)$product['fiado_price_usd'] - 2.0) > 0.0001
            || abs((float)$product['stock'] - 9.5) > 0.0001 || (int)$product['can_delete'] !== 0 || $product['category'] !== 'Limpieza') {
            throw new RuntimeException('La edición debe guardar ambos precios y la categoría y conservar el stock inicial y el calculado.');
        }
        try {
            deleteEntity($pdo, 'product', $productName);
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