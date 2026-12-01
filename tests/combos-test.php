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

        $pdo->prepare('INSERT INTO users(email) VALUES (?)')->execute(['combo-test@gmail.com']);
        $_SESSION['user_email'] = 'combo-test@gmail.com';
        $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)')->execute(['Proveedor combos', 'J-COMBO-1']);
        foreach (['Desodorante', 'Jabón'] as $name) {
            $pdo->prepare('INSERT INTO products(name, sale_price_usd, fiado_price_usd) VALUES (?, 2, 1.5)')->execute([$name]);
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

        $purchaseItems = $pdo->query("SELECT product_name, quantity, subtotal FROM purchase_items WHERE purchase_id = 'COMBO-TEST-PURCHASE' ORDER BY product_name")->fetchAll();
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
            throw new RuntimeException('Anotar un fiao debe crear el cliente escrito si aún no existe.');
        }
        $assertNear(availableProductStock($pdo, 'Desodorante'), 8, 'El fiao de un combo descuenta sus componentes');
        $assertNear(availableProductStock($pdo, 'Jabón'), 4, 'El fiao de un combo descuenta todos sus componentes');
        $assertNear((float)dashboardData($pdo)['combos'][0]['available'], 4, 'Disponibilidad después de fiar un combo');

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
            throw new RuntimeException('El detalle del fiao debe conservar el combo como artículo.');
        }
        $assertNear((float)$fiado['items'][0]['unit_price_usd'], 6, 'Actualizar el precio del combo en los fiados pendientes');
        $assertNear(availableProductStock($pdo, 'Desodorante'), 8, 'Editar componentes no debe cambiar la instantánea del fiao anterior');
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
        $assertNear(availableProductStock($pdo, 'Desodorante'), 10, 'Eliminar el fiao devuelve las existencias de sus componentes');

        deleteEntity($pdo, 'purchase', 'COMBO-TEST-PURCHASE');
        deleteEntity($pdo, 'combo', 'Combo limpieza');
        if ((int)$pdo->query("SELECT COUNT(*) FROM combos WHERE name = 'Combo limpieza'")->fetchColumn() !== 0) {
            throw new RuntimeException('El combo debe poder eliminarse cuando ya no queda historial asociado.');
        }

        fwrite(STDOUT, "combos-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';