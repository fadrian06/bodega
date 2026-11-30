<?php
declare(strict_types=1);

require __DIR__ . '/schema-test-helpers.php';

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
        $purchaseColumns = testTableColumns($pdo, 'purchases');
        $purchaseItemColumns = testTableColumns($pdo, 'purchase_items');
        $purchasePaymentColumns = testTableColumns($pdo, 'purchase_payments');
        if (($purchaseColumns['id']['type'] ?? '') !== 'TEXT' || !isset($purchaseColumns['supplier_rif'])
            || ($purchaseColumns['supplier_rif']['type'] ?? '') !== 'TEXT'
            || isset($purchaseColumns['purchases_supplier_rif'])
            || !isset($purchaseColumns['date']) || !isset($purchaseColumns['time'])
            || isset($purchaseColumns['supplier_id']) || isset($purchaseColumns['purchase_date']) || isset($purchaseColumns['purchase_time'])
            || isset($purchaseColumns['code']) || isset($purchaseColumns['business_id']) || isset($purchaseColumns['created_at'])
            || !isset($purchaseItemColumns['product_name']) || isset($purchaseItemColumns['product_id'])
            || ($purchaseItemColumns['purchase_id']['type'] ?? '') !== 'TEXT'
            || ($purchasePaymentColumns['purchase_id']['type'] ?? '') !== 'TEXT') {
            throw new RuntimeException('El esquema nuevo debe usar las columnas renombradas para compras y artículos.');
        }

        $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)')->execute(['Proveedor actual', 'J-98765432-1']);
        $supplierRif = 'J-98765432-1';
        $purchaseId = savePurchase($pdo, [
            'id' => 'FACT-100',
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => 'Artículo de prueba',
                'sale_price_usd' => '4',
                'fiado_price_usd' => '3.50',
                'quantity' => '1.145',
                'subtotal' => '6',
                'currency' => 'USD',
            ]],
        ]);
        $quantity = $pdo->prepare('SELECT quantity FROM purchase_items WHERE purchase_id = ?');
        $quantity->execute([$purchaseId]);
        if (abs((float)$quantity->fetchColumn() - 1.145) > 0.000001) {
            throw new RuntimeException('La cantidad de compra debe conservar tres decimales.');
        }
        savePaymentBatch($pdo, 'purchase', [
            'purchase_id' => $purchaseId,
            'exchange_rate' => '',
            'payments' => [
                ['amount' => '1', 'currency' => 'USD'],
                ['amount' => '1', 'currency' => 'USD'],
            ],
        ]);
        savePurchase($pdo, [
            'original_id' => $purchaseId,
            'id' => 'FACT-101',
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'payments' => [
                ['amount' => '0,50', 'currency' => 'USD'],
                ['amount' => '0,50', 'currency' => 'USD'],
            ],
            'items' => [[
                'description' => 'Artículo de prueba',
                'sale_price_usd' => '4',
                'fiado_price_usd' => '3.50',
                'quantity' => '3',
                'subtotal' => '6',
                'currency' => 'USD',
            ]],
        ]);
        if ((string)$pdo->query('SELECT purchase_id FROM purchase_items')->fetchColumn() !== 'FACT-101'
            || (string)$pdo->query('SELECT purchase_id FROM purchase_payments')->fetchColumn() !== 'FACT-101'
            || (int)$pdo->query("SELECT COUNT(*) FROM purchase_payments WHERE purchase_id = 'FACT-101'")->fetchColumn() !== 4
            || abs((float)$pdo->query("SELECT SUM(amount) FROM purchase_payments WHERE purchase_id = 'FACT-101'")->fetchColumn() - 3) > 0.0001) {
            throw new RuntimeException('El guardado debe mantener artículos y pagos vinculados al ID editado.');
        }

        $generatedId = savePurchase($pdo, [
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => 'Artículo de prueba',
                'sale_price_usd' => '4',
                'fiado_price_usd' => '3.50',
                'quantity' => '1',
                'subtotal' => '2',
                'currency' => 'USD',
            ]],
        ]);
        if (!preg_match('/^\d{6}(?:-\d+)?$/', $generatedId)) {
            throw new RuntimeException('Las compras sin ID deben recibir un identificador automático.');
        }

        $originalProduct = 'ROSAL AMARILLO *4R 600H';
        $renamedProduct = 'ROSAL AMARILLO 600H';
        $renamePurchaseId = savePurchase($pdo, [
            'id' => 'PRODUCT-RENAME-TEST',
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => $originalProduct,
                'sale_price_usd' => '3.25',
                'fiado_price_usd' => '2.75',
                'quantity' => '5',
                'subtotal' => '4.05',
                'currency' => 'USD',
            ]],
        ]);
        savePurchase($pdo, [
            'original_id' => $renamePurchaseId,
            'id' => $renamePurchaseId,
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => $renamedProduct,
                'sale_price_usd' => '0.81',
                'fiado_price_usd' => '0.71',
                'quantity' => '20',
                'subtotal' => '16.20',
                'currency' => 'USD',
            ]],
        ]);
        $oldProduct = $pdo->prepare('SELECT 1 FROM products WHERE name = ?');
        $oldProduct->execute([$originalProduct]);
        if ($oldProduct->fetchColumn() !== false) {
            throw new RuntimeException('Al renombrar el único artículo de una compra, el producto anterior huérfano debe salir del catálogo.');
        }
        if (abs(availableProductStock($pdo, $renamedProduct) - 20) > 0.000001) {
            throw new RuntimeException('El producto renombrado debe conservar la cantidad actualizada de la compra.');
        }

        $sharedProduct = 'Artículo de otra compra';
        $sharedPurchaseId = savePurchase($pdo, [
            'id' => 'SHARED-PRODUCT-1',
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => $sharedProduct,
                'sale_price_usd' => '1',
                'fiado_price_usd' => '0.90',
                'quantity' => '1',
                'subtotal' => '1',
                'currency' => 'USD',
            ]],
        ]);
        savePurchase($pdo, [
            'id' => 'SHARED-PRODUCT-2',
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => $sharedProduct,
                'sale_price_usd' => '1',
                'fiado_price_usd' => '0.90',
                'quantity' => '2',
                'subtotal' => '2',
                'currency' => 'USD',
            ]],
        ]);
        savePurchase($pdo, [
            'original_id' => $sharedPurchaseId,
            'id' => $sharedPurchaseId,
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => 'Artículo actualizado',
                'sale_price_usd' => '1',
                'fiado_price_usd' => '0.90',
                'quantity' => '1',
                'subtotal' => '1',
                'currency' => 'USD',
            ]],
        ]);
        $sharedProductLookup = $pdo->prepare('SELECT 1 FROM products WHERE name = ?');
        $sharedProductLookup->execute([$sharedProduct]);
        if ($sharedProductLookup->fetchColumn() === false) {
            throw new RuntimeException('El producto anterior debe conservarse mientras tenga otra compra asociada.');
        }

        fwrite(STDOUT, "purchases-schema-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';