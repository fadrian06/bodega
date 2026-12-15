<?php
declare(strict_types=1);

use App\ApiException;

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
        $purchaseItemColumns = testTableColumns($pdo, 'purchase_products');
        $purchasePaymentColumns = testTableColumns($pdo, 'purchase_payments');
        if (($purchaseColumns['id']['type'] ?? '') !== 'TEXT' || !isset($purchaseColumns['supplier_rif'])
            || ($purchaseColumns['supplier_rif']['type'] ?? '') !== 'TEXT'
            || isset($purchaseColumns['purchases_supplier_rif'])
            || !isset($purchaseColumns['date']) || !isset($purchaseColumns['time'])
            || isset($purchaseColumns['supplier_id']) || isset($purchaseColumns['purchase_date']) || isset($purchaseColumns['purchase_time'])
            || isset($purchaseColumns['code']) || isset($purchaseColumns['business_id']) || isset($purchaseColumns['created_at'])
            || !isset($purchaseItemColumns['product_name']) || isset($purchaseItemColumns['product_id'])
            || isset($purchaseItemColumns['purchase_name'])
            || ($purchaseItemColumns['purchase_id']['type'] ?? '') !== 'TEXT'
            || ($purchasePaymentColumns['purchase_id']['type'] ?? '') !== 'TEXT') {
            throw new RuntimeException('El esquema nuevo debe usar las columnas renombradas para compras y artículos.');
        }

        $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)')->execute(['Proveedor actual', 'J-98765432-1']);
        $supplierRif = 'J-98765432-1';
        saveEntity($pdo, 'product', [
            'name' => 'Artículo de prueba',
            'code' => 'PURCHASE-ARTICLE-1',
            'sale_price_usd' => '4',
            'fiado_price_usd' => '3.50',
            'unit' => 'kg',
        ]);
        $purchaseId = savePurchase($pdo, [
            'id' => 'FACT-100',
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => 'Artículo de prueba',
                'product_code' => 'PURCHASE-ARTICLE-1',
                'sale_price_usd' => '4',
                'fiado_price_usd' => '3.50',
                'quantity' => '1.145',
                'subtotal' => '6',
                'currency' => 'USD',
            ]],
        ]);
        $quantity = $pdo->prepare('SELECT quantity FROM purchase_products WHERE purchase_id = ?');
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
        $purchasePaymentsQuery = $pdo->prepare('SELECT id, paid_at FROM purchase_payments WHERE purchase_id = ? ORDER BY id');
        $purchasePaymentsQuery->execute([$purchaseId]);
        $originalPayments = $purchasePaymentsQuery->fetchAll(PDO::FETCH_ASSOC);
        savePurchase($pdo, [
            'original_id' => $purchaseId,
            'id' => 'FACT-101',
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'payments' => [
                ['id' => $originalPayments[0]['id'], 'amount' => '0,50', 'currency' => 'USD'],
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
        $purchasePaymentsQuery->execute(['FACT-101']);
        $updatedPayments = $purchasePaymentsQuery->fetchAll(PDO::FETCH_ASSOC);
        if ((string)$pdo->query('SELECT purchase_id FROM purchase_products')->fetchColumn() !== 'FACT-101'
            || count($updatedPayments) !== 2
            || (int)$updatedPayments[0]['id'] !== (int)$originalPayments[0]['id']
            || $updatedPayments[0]['paid_at'] !== $originalPayments[0]['paid_at']
            || abs((float)$pdo->query("SELECT SUM(amount) FROM purchase_payments WHERE purchase_id = 'FACT-101'")->fetchColumn() - 1) > 0.0001) {
            throw new RuntimeException('Editar los pagos debe actualizar los existentes, eliminar los omitidos y preservar su fecha.');
        }
        savePurchase($pdo, [
            'original_id' => 'FACT-101',
            'id' => 'FACT-101',
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'payments' => [],
            'items' => [[
                'description' => 'Artículo de prueba',
                'sale_price_usd' => '4',
                'fiado_price_usd' => '3.50',
                'quantity' => '3',
                'subtotal' => '6',
                'currency' => 'USD',
            ]],
        ]);
        if ((int)$pdo->query("SELECT COUNT(*) FROM purchase_payments WHERE purchase_id = 'FACT-101'")->fetchColumn() !== 0) {
            throw new RuntimeException('Editar una compra sin pagos debe permitir quitar todos los pagos registrados.');
        }

        $generatedId = savePurchase($pdo, [
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '36.5',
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
        savePaymentBatch($pdo, 'purchase', [
            'purchase_id' => $generatedId,
            'exchange_rate' => '36.5',
            'payments' => [['amount' => '0.25', 'currency' => 'USD']],
        ]);
        $generatedPaymentQuery = $pdo->prepare('SELECT id FROM purchase_payments WHERE purchase_id = ? ORDER BY id');
        $generatedPaymentQuery->execute([$generatedId]);
        $generatedPaymentId = $generatedPaymentQuery->fetchColumn();
        savePurchase($pdo, [
            'original_id' => $generatedId,
            'id' => $generatedId,
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '36.5',
            'payments' => [
                ['id' => $generatedPaymentId, 'amount' => '0.25', 'currency' => 'USD'],
                ['amount' => '36.5', 'currency' => 'BS'],
            ],
            'items' => [[
                'description' => 'Artículo de prueba',
                'sale_price_usd' => '4',
                'fiado_price_usd' => '3.50',
                'quantity' => '1',
                'subtotal' => '2',
                'currency' => 'USD',
            ]],
        ]);
        $foreignPaymentQuery = $pdo->prepare('SELECT id, exchange_rate FROM purchase_payments WHERE purchase_id = ? AND currency = ? ORDER BY id DESC LIMIT 1');
        $foreignPaymentQuery->execute([$generatedId, 'BS']);
        $foreignPayment = $foreignPaymentQuery->fetch(PDO::FETCH_ASSOC);
        if (!$foreignPayment || abs((float)$foreignPayment['exchange_rate'] - 36.5) > 0.000001) {
            throw new RuntimeException('Los pagos nuevos en bolívares deben usar la tasa de la compra.');
        }
        $foreignPaymentId = $foreignPayment['id'];
        try {
            savePurchase($pdo, [
                'original_id' => 'FACT-101',
                'id' => 'FACT-101',
                'supplier_id' => $supplierRif,
                'purchase_date' => '2026-11-27',
                'exchange_rate' => '',
                'payments' => [['id' => $foreignPaymentId, 'amount' => '9', 'currency' => 'USD']],
                'items' => [[
                    'description' => 'Artículo de prueba',
                    'sale_price_usd' => '4',
                    'fiado_price_usd' => '3.50',
                    'quantity' => '3',
                    'subtotal' => '6',
                    'currency' => 'USD',
                ]],
            ]);
            throw new RuntimeException('Una compra no debe poder editar el pago de otra compra.');
        } catch (ApiException $error) {
            if (!str_contains($error->getMessage(), 'no pertenece')) {
                throw $error;
            }
        }
        $foreignPaymentPurchase = $pdo->prepare('SELECT purchase_id FROM purchase_payments WHERE id = ?');
        $foreignPaymentPurchase->execute([$foreignPaymentId]);
        if ((string)$foreignPaymentPurchase->fetchColumn() !== $generatedId) {
            throw new RuntimeException('Rechazar un pago ajeno no debe modificarlo.');
        }

        $comboName = 'Combo solo compras de prueba';
        saveEntity($pdo, 'combo', [
            'name' => $comboName,
            'sale_price_usd' => '8',
            'fiado_price_usd' => '7',
            'available_to_customers' => '1',
            'items' => [['product_name' => 'Artículo de prueba', 'quantity' => '1']],
        ]);
        saveEntity($pdo, 'combo', [
            'original_name' => $comboName,
            'name' => $comboName,
            'available_to_customers' => '0',
            'items' => [['product_name' => 'Artículo de prueba', 'quantity' => '1']],
        ]);
        savePurchase($pdo, [
            'id' => 'INTERNAL-COMBO-TEST',
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => $comboName,
                'quantity' => '1',
                'subtotal' => '8',
                'currency' => 'USD',
            ]],
        ]);
        $comboPrices = $pdo->prepare('SELECT sale_price_usd, fiado_price_usd FROM combos WHERE name = ?');
        $comboPrices->execute([$comboName]);
        $comboPrices = $comboPrices->fetch(PDO::FETCH_ASSOC);
        if (!$comboPrices || (float)$comboPrices['sale_price_usd'] !== 8.0 || (float)$comboPrices['fiado_price_usd'] !== 7.0) {
            throw new RuntimeException('Comprar un combo solo para Compras no debe exigir ni reemplazar sus precios para clientes.');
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
                'product_code' => 'PURCHASE-ROSAL-1',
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
                'product_code' => 'PURCHASE-ROSAL-2',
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
                'product_code' => 'PURCHASE-SHARED-1',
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
                'product_code' => 'PURCHASE-UPDATED-1',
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

        $wholeProduct = saveEntity($pdo, 'product', [
            'name' => 'Producto solo entero',
            'sale_price_usd' => '2',
            'fiado_price_usd' => '1.50',
        ]);
        try {
            savePurchase($pdo, [
                'id' => 'DECIMAL-PURCHASE-TEST',
                'supplier_id' => $supplierRif,
                'purchase_date' => '2026-11-27',
                'exchange_rate' => '',
                'items' => [[
                    'description' => $wholeProduct,
                    'sale_price_usd' => '2',
                    'fiado_price_usd' => '1.50',
                    'quantity' => '1.5',
                    'subtotal' => '3',
                    'currency' => 'USD',
                ]],
            ]);
            throw new RuntimeException('No se debe aceptar una cantidad decimal para un producto que no las permite.');
        } catch (ApiException) {
        }
        try {
            savePurchase($pdo, [
                'id' => 'DECIMAL-NEW-PURCHASE-TEST',
                'supplier_id' => $supplierRif,
                'purchase_date' => '2026-11-27',
                'exchange_rate' => '',
                'items' => [[
                    'description' => 'Producto nuevo por unidad',
                    'sale_price_usd' => '2',
                    'fiado_price_usd' => '1.50',
                    'quantity' => '1.5',
                    'subtotal' => '3',
                    'currency' => 'USD',
                ]],
            ]);
            throw new RuntimeException('Una compra no debe crear un producto por unidad con cantidad fraccionaria.');
        } catch (ApiException) {
        }
        if ((int)$pdo->query("SELECT COUNT(*) FROM products WHERE name = 'Producto nuevo por unidad'")->fetchColumn() !== 0) {
            throw new RuntimeException('Una compra rechazada no debe dejar un producto nuevo huérfano.');
        }

        $weightProduct = saveEntity($pdo, 'product', [
            'name' => 'Producto por kilo',
            'sale_price_usd' => '2',
            'fiado_price_usd' => '1.50',
            'unit' => 'kg',
        ]);
        savePurchase($pdo, [
            'id' => 'DECIMAL-KG-PURCHASE-TEST',
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => $weightProduct,
                'sale_price_usd' => '2',
                'fiado_price_usd' => '1.50',
                'quantity' => '1.5',
                'subtotal' => '3',
                'currency' => 'USD',
            ]],
        ]);
        if (abs(availableProductStock($pdo, $weightProduct) - 1.5) > 0.000001) {
            throw new RuntimeException('Los productos medidos en kilogramos deben aceptar cantidades decimales.');
        }

        $componentOne = saveEntity($pdo, 'product', ['name' => 'Componente uno', 'sale_price_usd' => '3', 'fiado_price_usd' => '2']);
        $componentTwo = saveEntity($pdo, 'product', ['name' => 'Componente dos', 'sale_price_usd' => '4', 'fiado_price_usd' => '3']);
        saveEntity($pdo, 'combo', [
            'name' => 'Combo de prueba',
            'sale_price_usd' => '6',
            'fiado_price_usd' => '5',
            'items' => [
                ['product_name' => $componentOne, 'quantity' => '2'],
                ['product_name' => $componentTwo, 'quantity' => '1'],
            ],
        ]);
        $pdo->prepare("INSERT INTO users(email, role_name) VALUES ('buyer@example.com', 'Administrador')")->execute();
        $comboPurchaseId = 'COMBO-PURCHASE-TEST';
        $comboPurchase = [
            'id' => $comboPurchaseId,
            'supplier_id' => $supplierRif,
            'customer_name' => 'buyer@example.com',
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => 'Combo de prueba',
                'sale_price_usd' => '6',
                'fiado_price_usd' => '5',
                'quantity' => '2',
                'subtotal' => '10',
                'currency' => 'USD',
            ]],
        ];
        savePurchase($pdo, $comboPurchase);
        $comboPurchase['original_id'] = $comboPurchaseId;
        savePurchase($pdo, $comboPurchase);
        $savedComboPurchase = array_values(array_filter(
            dashboardData($pdo)['purchases'],
            static fn(array $purchase): bool => $purchase['id'] === $comboPurchaseId
        ))[0] ?? null;
        if (!$savedComboPurchase || count($savedComboPurchase['items']) !== 1
            || $savedComboPurchase['items'][0]['description'] !== 'Combo de prueba'
            || ($savedComboPurchase['items'][0]['item_type'] ?? '') !== 'combo'
            || $savedComboPurchase['customer_name'] !== 'buyer@example.com'
            || abs((float)$savedComboPurchase['items'][0]['quantity'] - 2) > 0.000001
            || abs(availableProductStock($pdo, $componentOne) - 4) > 0.000001
            || abs(availableProductStock($pdo, $componentTwo) - 2) > 0.000001) {
            throw new RuntimeException('Editar una compra debe preservar el combo como artículo y seguir sumando sus componentes a las existencias.');
        }
        try {
            deleteEntity($pdo, 'combo', 'Combo de prueba');
            throw new RuntimeException('No se debe eliminar un combo vinculado a una compra.');
        } catch (ApiException $error) {
            if (!str_contains($error->getMessage(), 'historial')) {
                throw $error;
            }
        }

        fwrite(STDOUT, "purchases-schema-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';