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
        if (!function_exists('comboStockMovements')) {
            throw new RuntimeException('Debe existir un historial de movimientos de cantidad por combo.');
        }

        $pdo = db();
        $email = 'combo-movements-test@gmail.com';
        $comboName = 'Combo historial';
        $pdo->prepare("INSERT INTO users(email, role_name) VALUES (?, 'Administrador')")->execute([$email]);
        $_SESSION['user_email'] = $email;
        $pdo->prepare('INSERT INTO products(code, name, initial_stock) VALUES (?, ?, ?)')->execute(['COMBO-MOVEMENTS-A', 'Producto A', 10]);
        $pdo->prepare('INSERT INTO products(code, name, initial_stock) VALUES (?, ?, ?)')->execute(['COMBO-MOVEMENTS-B', 'Producto B', 12]);
        $pdo->prepare('INSERT INTO combos(name, sale_price_usd, fiado_price_usd) VALUES (?, 8, 6)')->execute([$comboName]);
        $pdo->prepare('INSERT INTO combo_products(combo_name, product_name, quantity) VALUES (?, ?, ?)')->execute([$comboName, 'Producto A', 2]);
        $pdo->prepare('INSERT INTO combo_products(combo_name, product_name, quantity) VALUES (?, ?, ?)')->execute([$comboName, 'Producto B', 3]);
        $pdo->prepare('INSERT INTO suppliers(rif, name) VALUES (?, ?)')->execute(['J-COMBO-MOVEMENTS', 'Proveedor de combos']);
        $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute(['Cliente de combos']);

        $pdo->prepare("INSERT INTO purchases(id, supplier_rif, date, time, exchange_rate, customer_name) VALUES ('COMBO-MOVEMENTS-PURCHASE', 'J-COMBO-MOVEMENTS', '2026-01-01', '08:00', 1, 'Bodega')")->execute();
        $pdo->prepare('INSERT INTO purchase_combos(purchase_id, combo_name, quantity, subtotal, currency) VALUES (?, ?, ?, ?, ?)')
            ->execute(['COMBO-MOVEMENTS-PURCHASE', $comboName, 4, 32, 'USD']);

        $pdo->prepare('INSERT INTO sales(date, client_nickname) VALUES (?, ?)')->execute(['2026-01-02', 'Cliente de combos']);
        $saleId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO sale_combos(sale_id, combo_name, quantity, unit_price_usd) VALUES (?, ?, ?, ?)')
            ->execute([$saleId, $comboName, 1, 8]);

        $pdo->prepare('INSERT INTO fiados(client_nickname, date) VALUES (?, ?)')->execute(['Cliente de combos', '2026-01-03']);
        $fiadoId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO fiado_combos(fiado_id, combo_name, quantity, combo_fiado_price_usd) VALUES (?, ?, ?, ?)')
            ->execute([$fiadoId, $comboName, 2, 6]);

        $pdo->prepare("INSERT INTO withdrawals(date, reason, user_email) VALUES ('2026-01-04', 'gift', ?)")->execute([$email]);
        $withdrawalId = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO withdrawal_combos(withdrawal_id, combo_name, quantity, sale_price_usd) VALUES (?, ?, ?, ?)')
            ->execute([$withdrawalId, $comboName, 1, 8]);

        $history = comboStockMovements($pdo, $comboName);
        if (($history['combo']['name'] ?? null) !== $comboName || (int)$history['available'] !== 4) {
            throw new RuntimeException('El historial debe mostrar el combo y su disponibilidad actual calculada desde sus productos.');
        }
        if (array_column($history['movements'], 'type') !== ['purchase', 'sale', 'fiado', 'withdrawal']) {
            throw new RuntimeException('El historial debe incluir compras, ventas, fiados y retiros en orden cronológico.');
        }
        if (array_column($history['movements'], 'quantity') !== [4.0, -1.0, -2.0, -1.0]) {
            throw new RuntimeException('Las compras deben mostrarse como entradas y ventas, fiados y retiros como salidas.');
        }
        if (array_column($history['movements'], 'label') !== [
            'Compra a Proveedor de combos',
            'Venta a Cliente de combos',
            'Fiado de Cliente de combos',
            'Retiro por Regalo',
        ]) {
            throw new RuntimeException('Los movimientos deben identificar el origen y la contraparte correspondiente.');
        }
        if (count($history['components']) !== 2) {
            throw new RuntimeException('El historial debe incluir la composición actual usada para calcular disponibilidad.');
        }
        $restrictedHistory = filterComboStockMovementsByPermissions($history, ['combos', 'purchases', 'sales']);
        if (array_column($restrictedHistory['movements'], 'type') !== ['purchase', 'sale']) {
            throw new RuntimeException('El historial debe ocultar operaciones para las que el rol no tiene permiso.');
        }
        if (filterComboStockMovementsByPermissions($history, ['combos'])['movements'] !== []) {
            throw new RuntimeException('El permiso de combos no debe revelar movimientos de otras operaciones.');
        }

        $pdo->prepare('INSERT INTO combos(name, sale_price_usd, fiado_price_usd) VALUES (?, 8, 6)')->execute(['Combo sin historial']);
        $pdo->prepare('INSERT INTO combo_products(combo_name, product_name, quantity) VALUES (?, ?, 1)')->execute(['Combo sin historial', 'Producto A']);
        $unusedCombo = array_values(array_filter(
            dashboardData($pdo)['combos'],
            static fn(array $combo): bool => $combo['name'] === 'Combo sin historial'
        ))[0] ?? null;
        $usedCombo = array_values(array_filter(
            dashboardData($pdo)['combos'],
            static fn(array $combo): bool => $combo['name'] === $comboName
        ))[0] ?? null;
        if (!$unusedCombo || (int)$unusedCombo['can_delete'] !== 1 || !$usedCombo || (int)$usedCombo['can_delete'] !== 0) {
            throw new RuntimeException('La lista de combos debe exponer si cada combo puede eliminarse según su historial.');
        }

        try {
            comboStockMovements($pdo, 'Combo inexistente');
            throw new RuntimeException('No debe existir historial para un combo inexistente.');
        } catch (ApiException $error) {
            if ($error->status !== 404) {
                throw $error;
            }
        }

        fwrite(STDOUT, "combo-movements-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';