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
        $productColumns = array_column($pdo->query('PRAGMA table_info(products)')->fetchAll(), 'name');
        $fiadoItemColumns = array_column($pdo->query('PRAGMA table_info(fiado_products)')->fetchAll(), 'name');
        if (!in_array('fiado_price_usd', $productColumns, true)
            || !in_array('sale_price_usd', $productColumns, true)
            || in_array('price_usd', $productColumns, true)
            || !in_array('product_fiado_price_usd', $fiadoItemColumns, true)
            || in_array('product_price_usd', $fiadoItemColumns, true)) {
            throw new RuntimeException('El esquema debe separar precio de venta y precio de fiado.');
        }
        $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)')->execute(['Proveedor de prueba', 'J-12345678-9']);
        $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute(['Cliente de prueba']);
        $assertNear = static function (float $actual, float $expected, string $field): void {
            if (abs($actual - $expected) > 0.0001) {
                throw new RuntimeException("{$field}: esperado {$expected}, recibido {$actual}.");
            }
        };
        $getFiado = static function (int $id) use ($pdo): array {
            foreach (dashboardData($pdo)['fiados'] as $fiado) {
                if ((int)$fiado['id'] === $id) {
                    return $fiado;
                }
            }
            throw new RuntimeException('No se encontró el fiao de prueba.');
        };
        $createFiado = static function (string $productName, ?float $price = null, float $quantity = 1) use ($pdo): int {
            return saveFiado($pdo, [
                'client_id' => 'Cliente de prueba',
                'fiado_date' => '2026-11-27',
                'items' => [[
                    'product_id' => $productName,
                    'quantity' => (string)$quantity,
                    'unit_price_usd' => $price === null ? '' : (string)$price,
                ]],
            ]);
        };

        savePurchase($pdo, [
            'id' => 'PRICE-SYNC-STOCK',
            'supplier_id' => 'J-12345678-9',
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => 'Producto dinámico',
                'product_code' => 'TEST-DYNAMIC-PRODUCT',
                'sale_price_usd' => '20',
                'fiado_price_usd' => '10',
                'quantity' => '30',
                'subtotal' => '30',
                'currency' => 'USD',
            ]],
        ]);

        $partiallyPaidFiado = $createFiado('Producto dinámico', null, 2);
        savePayment($pdo, 'fiado', ['fiado_id' => $partiallyPaidFiado, 'amount' => '5', 'currency' => 'USD']);
        $openFiado = $createFiado('Producto dinámico');
        $paidFiado = $createFiado('Producto dinámico');
        savePayment($pdo, 'fiado', ['fiado_id' => $paidFiado, 'amount' => '10', 'currency' => 'USD']);

        saveFiado($pdo, [
            'id' => $openFiado,
            'client_id' => 'Cliente de prueba',
            'fiado_date' => '2026-11-27',
            'items' => [[
                'product_id' => 'Producto dinámico',
                'quantity' => '1',
                'unit_price_usd' => '11',
            ]],
        ]);
        $assertNear((float)$getFiado($openFiado)['items'][0]['unit_price_usd'], 11, 'Precio editado directamente en el fiao');
        $assertNear((float)$getFiado($partiallyPaidFiado)['items'][0]['unit_price_usd'], 10, 'Editar un fiao no debe propagar su precio a otro fiao');
        $assertNear((float)$pdo->query("SELECT fiado_price_usd FROM products WHERE name = 'Producto dinámico'")->fetchColumn(), 10, 'Editar un fiao no debe cambiar el precio de fiado del catálogo');

        saveEntity($pdo, 'product', [
            'original_name' => 'Producto dinámico',
            'name' => 'Producto dinámico',
            'sale_price_usd' => '12',
            'fiado_price_usd' => '10',
            'category_name' => '',
        ]);
        $assertNear((float)$getFiado($partiallyPaidFiado)['items'][0]['unit_price_usd'], 10, 'Cambiar solo el precio de venta no debe ajustar fiados abiertos');
        $assertNear((float)$getFiado($openFiado)['items'][0]['unit_price_usd'], 11, 'Cambiar solo el precio de venta conserva los precios particulares de los fiados');
        $assertNear((float)$pdo->query("SELECT sale_price_usd FROM products WHERE name = 'Producto dinámico'")->fetchColumn(), 12, 'El precio de venta se guarda separado');

        saveEntity($pdo, 'product', [
            'original_name' => 'Producto dinámico',
            'name' => 'Producto dinámico',
            'sale_price_usd' => '12',
            'fiado_price_usd' => '12',
            'category_name' => '',
        ]);
        $assertNear((float)$getFiado($partiallyPaidFiado)['items'][0]['unit_price_usd'], 12, 'Actualizar el producto debe ajustar un fiao parcialmente pagado');
        $assertNear((float)$getFiado($openFiado)['items'][0]['unit_price_usd'], 12, 'Actualizar el producto debe ajustar un fiao abierto');
        $assertNear((float)$getFiado($paidFiado)['items'][0]['unit_price_usd'], 10, 'Actualizar el producto no debe modificar un fiao pagado');

        savePurchase($pdo, [
            'id' => 'PRICE-SYNC-UPDATE',
            'supplier_id' => 'J-12345678-9',
            'purchase_date' => '2026-11-28',
            'exchange_rate' => '',
            'items' => [[
                'description' => 'Producto dinámico',
                'sale_price_usd' => '13',
                'fiado_price_usd' => '13',
                'quantity' => '1',
                'subtotal' => '10',
                'currency' => 'USD',
            ]],
        ]);
        $assertNear((float)$getFiado($partiallyPaidFiado)['items'][0]['unit_price_usd'], 13, 'Actualizar el precio desde Compras');
        $assertNear((float)$getFiado($openFiado)['items'][0]['unit_price_usd'], 13, 'Compras debe actualizar todos los fiados abiertos');
        $assertNear((float)$getFiado($paidFiado)['items'][0]['unit_price_usd'], 10, 'Compras debe conservar el precio del fiao pagado');
        saveFiado($pdo, [
            'id' => $openFiado,
            'client_id' => 'Cliente de prueba',
            'fiado_date' => '2026-11-27',
            'items' => [[
                'product_id' => 'Producto dinámico',
                'quantity' => '1',
                'unit_price_usd' => '14',
            ]],
        ]);
        $assertNear((float)$getFiado($openFiado)['items'][0]['unit_price_usd'], 14, 'La edición debe conservar el precio indicado para ese fiao');
        $assertNear((float)$getFiado($partiallyPaidFiado)['items'][0]['unit_price_usd'], 13, 'Editar un fiao no debe propagar su precio a otro fiao');
        $assertNear((float)$pdo->query("SELECT fiado_price_usd FROM products WHERE name = 'Producto dinámico'")->fetchColumn(), 13, 'Editar un fiao no debe cambiar el precio del catálogo');

        $productionId = saveProduction($pdo, [
            'production_description' => 'Queso',
            'product_code' => 'TEST-DYNAMIC-CHEESE',
            'production_date' => '2026-11-27',
            'quantity' => '5',
            'inputs' => [['product_name' => 'Producto dinámico', 'quantity' => '1']],
            'sale_price_usd' => '8',
            'fiado_price_usd' => '8',
        ]);
        $openCheeseFiado = $createFiado('Queso');
        $paidCheeseFiado = $createFiado('Queso');
        savePayment($pdo, 'fiado', ['fiado_id' => $paidCheeseFiado, 'amount' => '8', 'currency' => 'USD']);
        saveProduction($pdo, [
            'id' => $productionId,
            'production_description' => 'Queso',
            'production_date' => '2026-11-27',
            'quantity' => '5',
            'inputs' => [['product_name' => 'Producto dinámico', 'quantity' => '1']],
            'sale_price_usd' => '9',
            'fiado_price_usd' => '8',
        ]);
        $assertNear((float)$getFiado($openCheeseFiado)['items'][0]['unit_price_usd'], 8, 'Cambiar el precio de venta en Producciones no debe cambiar los fiados');
        saveProduction($pdo, [
            'id' => $productionId,
            'production_description' => 'Queso',
            'production_date' => '2026-11-27',
            'quantity' => '5',
            'inputs' => [['product_name' => 'Producto dinámico', 'quantity' => '1']],
            'sale_price_usd' => '9',
            'fiado_price_usd' => '9',
        ]);
        $assertNear((float)$getFiado($openCheeseFiado)['items'][0]['unit_price_usd'], 9, 'Actualizar el precio de fiado desde Producciones');
        $assertNear((float)$getFiado($paidCheeseFiado)['items'][0]['unit_price_usd'], 8, 'Producciones debe conservar el precio del fiao pagado');

        fwrite(STDOUT, "fiado-price-sync-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';