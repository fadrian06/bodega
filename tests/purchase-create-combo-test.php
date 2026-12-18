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
        $supplierRif = 'J-PURCHASE-COMBO-1';
        $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)')->execute(['Proveedor combos', $supplierRif]);

        $purchaseId = savePurchase($pdo, [
            'id' => 'PURCHASE-NEW-COMBO',
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-12-17',
            'exchange_rate' => '100',
            'items' => [[
                'item_type' => 'combo',
                'description' => 'Combo de lanzamiento',
                'quantity' => '2',
                'subtotal' => '20',
                'currency' => 'USD',
                'new_combo' => [
                    'available_to_customers' => '1',
                    'sale_price_usd' => '12',
                    'fiado_price_usd' => '11',
                    'items' => [[
                        'product_name' => 'Yogur nuevo',
                        'product_code' => 'PURCHASE-COMBO-YOGUR',
                        'unit' => 'unit',
                        'sale_price_usd' => '2',
                        'fiado_price_usd' => '1.80',
                        'initial_stock' => '0',
                        'quantity' => '3',
                    ]],
                ],
            ]],
        ]);

        $combo = $pdo->prepare('SELECT sale_price_usd, fiado_price_usd FROM combos WHERE name = ?');
        $combo->execute(['Combo de lanzamiento']);
        $savedCombo = $combo->fetch(PDO::FETCH_ASSOC);
        if (!$savedCombo) {
            throw new RuntimeException('La compra debe crear el combo nuevo en el catálogo.');
        }
        if (abs((float)$savedCombo['sale_price_usd'] - 12) > 0.000001
            || abs((float)$savedCombo['fiado_price_usd'] - 11) > 0.000001) {
            throw new RuntimeException('El combo nuevo debe guardar sus precios para clientes.');
        }

        $component = $pdo->prepare('SELECT name, unit FROM products WHERE code = ?');
        $component->execute(['PURCHASE-COMBO-YOGUR']);
        $savedComponent = $component->fetch(PDO::FETCH_ASSOC);
        if (!$savedComponent || $savedComponent['name'] !== 'Yogur nuevo' || $savedComponent['unit'] !== null) {
            throw new RuntimeException('La composición de compra debe registrar el producto nuevo del combo.');
        }

        $composition = $pdo->prepare('SELECT quantity FROM combo_products WHERE combo_name = ? AND product_name = ?');
        $composition->execute(['Combo de lanzamiento', 'Yogur nuevo']);
        if (abs((float)$composition->fetchColumn() - 3) > 0.000001) {
            throw new RuntimeException('El combo creado desde una compra debe conservar las cantidades de sus componentes.');
        }

        $purchaseCombo = $pdo->prepare('SELECT id, quantity FROM purchase_combos WHERE purchase_id = ? AND combo_name = ?');
        $purchaseCombo->execute([$purchaseId, 'Combo de lanzamiento']);
        $savedPurchaseCombo = $purchaseCombo->fetch(PDO::FETCH_ASSOC);
        if (!$savedPurchaseCombo || abs((float)$savedPurchaseCombo['quantity'] - 2) > 0.000001) {
            throw new RuntimeException('La compra debe guardar la cantidad adquirida del combo.');
        }

        $movement = $pdo->prepare('SELECT quantity, purchase_combo_id FROM purchase_products WHERE purchase_id = ? AND product_name = ?');
        $movement->execute([$purchaseId, 'Yogur nuevo']);
        $savedMovement = $movement->fetch(PDO::FETCH_ASSOC);
        if (!$savedMovement || abs((float)$savedMovement['quantity'] - 6) > 0.000001
            || (int)$savedMovement['purchase_combo_id'] !== (int)$savedPurchaseCombo['id']
            || abs(availableProductStock($pdo, 'Yogur nuevo') - 6) > 0.000001) {
            throw new RuntimeException('El inventario debe sumar los productos según la cantidad comprada del combo.');
        }

        try {
            savePurchase($pdo, [
                'id' => 'PURCHASE-INVALID-COMBO',
                'supplier_id' => $supplierRif,
                'purchase_date' => '2026-12-17',
                'exchange_rate' => '100',
                'items' => [[
                    'item_type' => 'combo',
                    'description' => 'Combo inválido',
                    'quantity' => '1',
                    'subtotal' => '5',
                    'currency' => 'USD',
                    'new_combo' => ['available_to_customers' => false, 'items' => []],
                ]],
            ]);
            throw new RuntimeException('La API debe rechazar combos nuevos sin productos.');
        } catch (App\ApiException) {
            $invalidPurchase = $pdo->prepare('SELECT COUNT(*) FROM purchases WHERE id = ?');
            $invalidPurchase->execute(['PURCHASE-INVALID-COMBO']);
            if ((int)$invalidPurchase->fetchColumn() !== 0 || $pdo->inTransaction()) {
                throw new RuntimeException('El alta de un combo inválido debe revertir toda la compra.');
            }
        }

        $productPurchaseId = savePurchase($pdo, [
            'id' => 'PURCHASE-NEW-PRODUCT',
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-12-17',
            'exchange_rate' => '100',
            'items' => [[
                'item_type' => 'product',
                'description' => 'Harina nueva',
                'product_code' => 'PURCHASE-NEW-FLOUR',
                'unit' => 'kg',
                'sale_price_usd' => '4',
                'fiado_price_usd' => '3.50',
                'quantity' => '1.25',
                'subtotal' => '5',
                'currency' => 'USD',
            ]],
        ]);
        $newProduct = $pdo->prepare('SELECT name, unit FROM products WHERE code = ?');
        $newProduct->execute(['PURCHASE-NEW-FLOUR']);
        $savedNewProduct = $newProduct->fetch(PDO::FETCH_ASSOC);
        if (!$savedNewProduct || $savedNewProduct['name'] !== 'Harina nueva' || $savedNewProduct['unit'] !== 'kg'
            || abs(availableProductStock($pdo, 'Harina nueva') - 1.25) > 0.000001
            || $productPurchaseId !== 'PURCHASE-NEW-PRODUCT') {
            throw new RuntimeException('La compra debe crear el producto nuevo con su unidad y sumar las unidades compradas.');
        }

        fwrite(STDOUT, "purchase-create-combo-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';