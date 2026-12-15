<?php
declare(strict_types=1);

use App\ApiException;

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

        $pdo->prepare('INSERT INTO users(email) VALUES (?)')->execute(['combo-test@gmail.com']);
        $_SESSION['user_email'] = 'combo-test@gmail.com';
        $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)')->execute(['Proveedor combos', 'J-COMBO-1']);
        foreach (['Desodorante', 'Jabón'] as $index => $name) {
            $pdo->prepare('INSERT INTO products(code, name, sale_price_usd, fiado_price_usd) VALUES (?, ?, 2, 1.5)')->execute(['COMBO-PRODUCT-' . $index, $name]);
        }

        saveEntity($pdo, 'combo', [
            'name' => 'Combo limpieza',
            'sale_price_usd' => '5',
            'fiado_price_usd' => '4',
            'items' => [
                ['product_name' => 'Desodorante', 'quantity' => '2'],
                ['product_name' => 'Jabón', 'quantity' => '1'],
            ],
        ]);

        savePurchase($pdo, [
            'id' => 'COMBO-TEST-PURCHASE',
            'supplier_id' => 'J-COMBO-1',
            'purchase_date' => '2026-11-29',
            'items' => [[
                'description' => 'Combo limpieza',
                'sale_price_usd' => '5',
                'fiado_price_usd' => '4',
                'quantity' => '5',
                'subtotal' => '10',
                'currency' => 'USD',
            ]],
        ]);

        $purchaseItems = $pdo->query("SELECT product_name, quantity, subtotal FROM purchase_products WHERE purchase_id = 'COMBO-TEST-PURCHASE' ORDER BY product_name")->fetchAll();
        if (count($purchaseItems) !== 2 || $purchaseItems[0]['product_name'] !== 'Desodorante' || $purchaseItems[1]['product_name'] !== 'Jabón') {
            throw new RuntimeException('La compra de un combo debe convertirse en movimientos de sus productos componentes.');
        }
        $assertNear((float)$purchaseItems[0]['quantity'], 10, 'Unidades compradas de Desodorante en combos');
        $assertNear((float)$purchaseItems[1]['quantity'], 5, 'Unidades compradas de Jabón en combos');
        $assertNear((float)$purchaseItems[0]['subtotal'] + (float)$purchaseItems[1]['subtotal'], 10, 'Distribución del subtotal de compra del combo');

        $data = dashboardData($pdo);
        $combo = $data['combos'][0] ?? null;
        if (!$combo || $combo['name'] !== 'Combo limpieza') {
            throw new RuntimeException('El combo guardado debe aparecer en los datos de la aplicación.');
        }
        $assertNear((float)$combo['available'], 5, 'Disponibilidad calculada del combo comprado');

        $fiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente combo',
            'fiado_date' => '2026-11-29',
            'items' => [[
                'item_type' => 'combo',
                'product_id' => 'Combo limpieza',
                'quantity' => '1',
                'unit_price_usd' => '4',
            ]],
        ]);
        if ((int)$pdo->query("SELECT COUNT(*) FROM clients WHERE nickname = 'Cliente combo'")->fetchColumn() !== 1) {
            throw new RuntimeException('Anotar un fiado debe crear el cliente escrito si aún no existe.');
        }
        $assertNear(availableProductStock($pdo, 'Desodorante'), 8, 'El fiado de un combo descuenta sus componentes');
        $assertNear(availableProductStock($pdo, 'Jabón'), 4, 'El fiado de un combo descuenta todos sus componentes');
        $assertNear((float)dashboardData($pdo)['combos'][0]['available'], 4, 'Disponibilidad después de fiar un combo');

        $partiallyPaidComboFiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente combo',
            'fiado_date' => '2026-11-29',
            'items' => [['item_type' => 'combo', 'product_id' => 'Combo limpieza', 'quantity' => '2']],
        ]);
        savePayment($pdo, 'fiado', ['fiado_id' => $partiallyPaidComboFiadoId, 'amount' => '4', 'currency' => 'USD']);
        $paidComboFiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente combo',
            'fiado_date' => '2026-11-29',
            'items' => [['item_type' => 'combo', 'product_id' => 'Combo limpieza', 'quantity' => '1']],
        ]);
        savePayment($pdo, 'fiado', ['fiado_id' => $paidComboFiadoId, 'amount' => '4', 'currency' => 'USD']);

        saveEntity($pdo, 'combo', [
            'original_name' => 'Combo limpieza',
            'name' => 'Combo limpieza',
            'sale_price_usd' => '5',
            'fiado_price_usd' => '6',
            'items' => [
                ['product_name' => 'Desodorante', 'quantity' => '3'],
                ['product_name' => 'Jabón', 'quantity' => '1'],
            ],
        ]);
        $fiado = array_values(array_filter(dashboardData($pdo)['fiados'], static fn(array $item): bool => (int)$item['id'] === $fiadoId))[0] ?? null;
        if (!$fiado || count($fiado['items']) !== 1 || $fiado['items'][0]['item_type'] !== 'combo') {
            throw new RuntimeException('El detalle del fiado debe conservar el combo como artículo.');
        }
        $assertNear((float)$fiado['items'][0]['unit_price_usd'], 6, 'Editar el precio del combo debe actualizar el precio de los fiados pendientes');
        $partiallyPaidFiado = array_values(array_filter(dashboardData($pdo)['fiados'], static fn(array $item): bool => (int)$item['id'] === $partiallyPaidComboFiadoId))[0] ?? null;
        $paidFiado = array_values(array_filter(dashboardData($pdo)['fiados'], static fn(array $item): bool => (int)$item['id'] === $paidComboFiadoId))[0] ?? null;
        if (!$partiallyPaidFiado || !$paidFiado) {
            throw new RuntimeException('Los fiados de combos deben conservarse después del cambio de precio.');
        }
        $assertNear((float)$partiallyPaidFiado['items'][0]['unit_price_usd'], 6, 'Actualizar el precio debe ajustar también los fiados parcialmente pagados');
        $assertNear((float)$partiallyPaidFiado['balance_usd'], 8, 'El saldo debe recalcularse con el nuevo precio y conservar los pagos registrados');
        $assertNear((float)$paidFiado['items'][0]['unit_price_usd'], 4, 'Actualizar el precio no debe modificar los fiados pagados');
        $assertNear((float)$paidFiado['payments'][0]['amount'], 4, 'Actualizar el precio no debe alterar los pagos registrados');
        deleteEntity($pdo, 'fiado', $partiallyPaidComboFiadoId);
        deleteEntity($pdo, 'fiado', $paidComboFiadoId);
        $assertNear(availableProductStock($pdo, 'Desodorante'), 8, 'Editar componentes no debe cambiar la instantánea del fiado anterior');
        $assertNear((float)dashboardData($pdo)['combos'][0]['available'], 2, 'Disponibilidad con la nueva composición del combo');

        try {
            saveFiado($pdo, [
                'client_id' => 'Cliente combo',
                'fiado_date' => '2026-11-29',
                'items' => [['item_type' => 'combo', 'product_id' => 'Combo limpieza', 'quantity' => '3', 'unit_price_usd' => '6']],
            ]);
            throw new RuntimeException('No debe permitirse fiar más combos de los disponibles.');
        } catch (ApiException $error) {
            if (!str_contains($error->getMessage(), 'Combo limpieza')) {
                throw $error;
            }
        }

        $withdrawalId = saveEntity($pdo, 'withdrawal', [
            'item_type' => 'combo',
            'combo_name' => 'Combo limpieza',
            'withdrawal_date' => '2026-11-29',
            'quantity' => '1',
            'reason' => 'gift',
        ]);
        $assertNear(availableProductStock($pdo, 'Desodorante'), 5, 'Retirar un combo descuenta sus componentes');
        $assertNear(availableProductStock($pdo, 'Jabón'), 3, 'Retirar combo descuenta cada producto de la composición guardada');

        saveEntity($pdo, 'withdrawal', [
            'id' => $withdrawalId,
            'item_type' => 'combo',
            'combo_name' => 'Combo limpieza',
            'withdrawal_date' => '2026-11-29',
            'quantity' => '1',
            'reason' => 'personal',
        ]);
        $assertNear(availableProductStock($pdo, 'Desodorante'), 5, 'Editar el retiro conserva la cantidad de componentes');

        $withdrawal = array_values(array_filter(dashboardData($pdo)['withdrawals'], static fn(array $item): bool => $item['item_type'] === 'combo'))[0] ?? null;
        if (!$withdrawal || (int)$withdrawal['id'] !== $withdrawalId) {
            throw new RuntimeException('Los retiros de combos deben aparecer en el historial.');
        }
        try {
            deleteEntity($pdo, 'combo', 'Combo limpieza');
            throw new RuntimeException('No debe eliminarse un combo que aún tenga fiados o retiros en su historial.');
        } catch (ApiException $error) {
            if ($error->status !== 409) {
                throw $error;
            }
        }
        deleteEntity($pdo, 'withdrawal', $withdrawalId, ['item_type' => 'combo']);
        $assertNear(availableProductStock($pdo, 'Desodorante'), 8, 'Eliminar un retiro devuelve las existencias de sus componentes');

        deleteEntity($pdo, 'fiado', $fiadoId);
        $assertNear(availableProductStock($pdo, 'Desodorante'), 10, 'Eliminar el fiado devuelve las existencias de sus componentes');

        deleteEntity($pdo, 'purchase', 'COMBO-TEST-PURCHASE');
        deleteEntity($pdo, 'combo', 'Combo limpieza');
        if ((int)$pdo->query("SELECT COUNT(*) FROM combos WHERE name = 'Combo limpieza'")->fetchColumn() !== 0) {
            throw new RuntimeException('El combo debe poder eliminarse cuando ya no queda historial asociado.');
        }

        saveEntity($pdo, 'combo', [
            'name' => 'Combo precio histórico',
            'sale_price_usd' => '3',
            'fiado_price_usd' => '3',
            'items' => [['product_name' => 'Desodorante', 'quantity' => '1']],
        ]);
        savePurchase($pdo, [
            'id' => 'COMBO-PRICE-SYNC',
            'supplier_id' => 'J-COMBO-1',
            'purchase_date' => '2026-11-29',
            'exchange_rate' => '',
            'items' => [[
                'description' => 'Combo precio histórico',
                'sale_price_usd' => '3',
                'fiado_price_usd' => '3',
                'quantity' => '5',
                'subtotal' => '5',
                'currency' => 'USD',
            ]],
        ]);
        $purchaseUpdatedFiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente combo',
            'fiado_date' => '2026-11-29',
            'items' => [[
                'item_type' => 'combo',
                'product_id' => 'Combo precio histórico',
                'quantity' => '1',
                'unit_price_usd' => '3',
            ]],
        ]);
        savePurchase($pdo, [
            'original_id' => 'COMBO-PRICE-SYNC',
            'id' => 'COMBO-PRICE-SYNC',
            'supplier_id' => 'J-COMBO-1',
            'purchase_date' => '2026-11-30',
            'exchange_rate' => '',
            'items' => [[
                'description' => 'Combo precio histórico',
                'sale_price_usd' => '5',
                'fiado_price_usd' => '5',
                'quantity' => '5',
                'subtotal' => '5',
                'currency' => 'USD',
            ]],
        ]);
        $purchaseUpdatedFiado = array_values(array_filter(dashboardData($pdo)['fiados'], static fn(array $item): bool => (int)$item['id'] === $purchaseUpdatedFiadoId))[0] ?? null;
        if (!$purchaseUpdatedFiado) {
            throw new RuntimeException('El fiado anterior debe conservarse después de editar la compra del combo.');
        }
        $assertNear((float)$purchaseUpdatedFiado['items'][0]['unit_price_usd'], 5, 'Editar una compra debe actualizar el precio de los fiados pendientes del combo');
        $assertNear((float)$pdo->query("SELECT fiado_price_usd FROM combos WHERE name = 'Combo precio histórico'")->fetchColumn(), 5, 'Editar una compra debe actualizar el precio vigente del combo');
        deleteEntity($pdo, 'fiado', $purchaseUpdatedFiadoId);
        deleteEntity($pdo, 'purchase', 'COMBO-PRICE-SYNC');
        deleteEntity($pdo, 'combo', 'Combo precio histórico');

        saveEntity($pdo, 'combo', [
            'name' => 'Combo de productos nuevos',
            'sale_price_usd' => '3',
            'fiado_price_usd' => '2.5',
            'items' => [[
                'product_name' => 'Galletas María',
                'name' => 'Galletas María',
                'quantity' => '2.5',
                'unit' => 'kg',
                'sale_price_usd' => '1.75',
                'fiado_price_usd' => '2',
                'initial_stock' => '4.5',
            ]],
        ]);
        $newProduct = $pdo->query("SELECT name, code, sale_price_usd, fiado_price_usd, initial_stock, unit FROM products WHERE name = 'Galletas María'")->fetch();
        if (!$newProduct || $newProduct['name'] !== 'Galletas María' || $newProduct['code'] === ''
            || (float)$newProduct['sale_price_usd'] !== 1.75 || (float)$newProduct['fiado_price_usd'] !== 2.0
            || (float)$newProduct['initial_stock'] !== 4.5 || $newProduct['unit'] !== 'kg') {
            throw new RuntimeException('Los productos nuevos del combo deben guardar unidad, precios y cantidad disponible inicial.');
        }
        $newComboProduct = $pdo->query("SELECT cp.product_name, cp.quantity, p.name FROM combo_products cp JOIN products p ON p.name = cp.product_name WHERE cp.combo_name = 'Combo de productos nuevos'")->fetch();
        if (!$newComboProduct || $newComboProduct['product_name'] !== 'Galletas María' || $newComboProduct['name'] !== 'Galletas María' || (float)$newComboProduct['quantity'] !== 2.5) {
            throw new RuntimeException('El combo debe vincular la descripción nueva al producto creado automáticamente.');
        }
        try {
            saveEntity($pdo, 'combo', [
                'name' => 'Combo de producto fraccionado nuevo',
                'sale_price_usd' => '3',
                'fiado_price_usd' => '2.5',
                'items' => [['product_name' => 'Producto fraccionado nuevo', 'quantity' => '1.5']],
            ]);
            throw new RuntimeException('Un producto nuevo de combo, que queda como unidad, no debe aceptar cantidades fraccionarias.');
        } catch (ApiException) {
        }
        if ((int)$pdo->query("SELECT COUNT(*) FROM products WHERE name = 'Producto fraccionado nuevo'")->fetchColumn() !== 0) {
            throw new RuntimeException('Un combo rechazado no debe dejar productos nuevos huérfanos.');
        }
        try {
            saveEntity($pdo, 'combo', [
                'name' => 'Combo inicial fraccionario inválido',
                'sale_price_usd' => '3',
                'fiado_price_usd' => '2.5',
                'items' => [[
                    'product_name' => 'Producto unidad con fracción',
                    'quantity' => '1',
                    'unit' => 'unit',
                    'initial_stock' => '1.5',
                ]],
            ]);
            throw new RuntimeException('La cantidad inicial de un producto por unidad debe ser entera.');
        } catch (ApiException $error) {
            if ($error->getMessage() !== 'Este producto solo admite cantidades iniciales enteras.') {
                throw $error;
            }
        }
        if ((int)$pdo->query("SELECT COUNT(*) FROM products WHERE name = 'Producto unidad con fracción'")->fetchColumn() !== 0) {
            throw new RuntimeException('Un combo rechazado por cantidad inicial fraccionaria no debe dejar productos nuevos huérfanos.');
        }

        $restrictedComboName = 'Combo solo en compras';
        saveEntity($pdo, 'combo', [
            'name' => $restrictedComboName,
            'available_to_customers' => '0',
            'items' => [['product_name' => 'Desodorante', 'quantity' => '1']],
        ]);
        $restrictedCombo = array_values(array_filter(dashboardData($pdo)['combos'], static fn(array $item): bool => $item['name'] === $restrictedComboName))[0] ?? null;
        if (!$restrictedCombo || (int)$restrictedCombo['available_to_customers'] !== 0
            || (float)$restrictedCombo['sale_price_usd'] !== 0.0 || (float)$restrictedCombo['fiado_price_usd'] !== 0.0) {
            throw new RuntimeException('Un combo solo para compras debe guardarse sin precios para clientes.');
        }
        saveEntity($pdo, 'combo', [
            'original_name' => 'Combo de productos nuevos',
            'name' => 'Combo de productos nuevos',
            'available_to_customers' => '0',
            'items' => [['product_name' => 'Galletas María', 'quantity' => '2']],
        ]);
        $existingRestrictedCombo = array_values(array_filter(dashboardData($pdo)['combos'], static fn(array $item): bool => $item['name'] === 'Combo de productos nuevos'))[0] ?? null;
        if (!$existingRestrictedCombo || (int)$existingRestrictedCombo['available_to_customers'] !== 0
            || (float)$existingRestrictedCombo['sale_price_usd'] !== 3.0 || (float)$existingRestrictedCombo['fiado_price_usd'] !== 2.5) {
            throw new RuntimeException('Restringir un combo existente sin precios no debe borrar sus precios guardados.');
        }
        try {
            saveEntity($pdo, 'combo', [
                'name' => 'Combo público sin precios',
                'available_to_customers' => '1',
                'items' => [['product_name' => 'Desodorante', 'quantity' => '1']],
            ]);
            throw new RuntimeException('Los precios deben seguir siendo obligatorios para combos disponibles para clientes.');
        } catch (ApiException $error) {
            if ($error->getMessage() !== 'Revisa los valores numéricos ingresados.') {
                throw $error;
            }
        }
        $assertRejected = static function (callable $operation): void {
            try {
                $operation();
                throw new RuntimeException('No debe usarse un combo restringido fuera de Compras.');
            } catch (ApiException $error) {
                if ($error->getMessage() !== 'Este combo solo está disponible para compras.') {
                    throw $error;
                }
            }
        };
        $assertRejected(static fn() => saveEntity($pdo, 'sale', [
            'client_id' => 'Cliente combo',
            'sale_date' => '2026-11-30',
            'items' => [['item_type' => 'combo', 'product_id' => $restrictedComboName, 'quantity' => '1', 'unit_price_usd' => '1']],
            'payments' => [['amount' => '1', 'currency' => 'USD']],
        ]));
        $assertRejected(static fn() => saveFiado($pdo, [
            'client_id' => 'Cliente combo',
            'fiado_date' => '2026-11-30',
            'items' => [['item_type' => 'combo', 'product_id' => $restrictedComboName, 'quantity' => '1', 'unit_price_usd' => '1']],
        ]));
        $assertRejected(static fn() => saveEntity($pdo, 'withdrawal', [
            'item_type' => 'combo',
            'combo_name' => $restrictedComboName,
            'withdrawal_date' => '2026-11-30',
            'quantity' => '1',
            'reason' => 'personal',
        ]));
        savePurchase($pdo, [
            'id' => 'COMBO-RESTRICTED-PURCHASE',
            'supplier_id' => 'J-COMBO-1',
            'purchase_date' => '2026-11-30',
            'items' => [[
                'description' => $restrictedComboName,
                'sale_price_usd' => '1',
                'fiado_price_usd' => '1',
                'quantity' => '1',
                'subtotal' => '4',
                'currency' => 'USD',
            ]],
        ]);
        deleteEntity($pdo, 'purchase', 'COMBO-RESTRICTED-PURCHASE');
        deleteEntity($pdo, 'combo', $restrictedComboName);

        fwrite(STDOUT, "combos-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';