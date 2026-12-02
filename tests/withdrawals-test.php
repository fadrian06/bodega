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
        $tableExists = $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'stock_withdrawals'")->fetchColumn();
        if ($tableExists === false) {
            throw new RuntimeException('Debe existir una tabla para registrar retiros de inventario.');
        }

        $columns = array_column($pdo->query('PRAGMA table_info(stock_withdrawals)')->fetchAll(), 'name');
        foreach (['id', 'product_name', 'date', 'quantity', 'reason', 'user_email'] as $column) {
            if (!in_array($column, $columns, true)) {
                throw new RuntimeException("Falta la columna {$column} en el historial de retiros.");
            }
        }
        $userForeignKey = array_filter(
            $pdo->query('PRAGMA foreign_key_list(stock_withdrawals)')->fetchAll(),
            static fn(array $foreignKey): bool => $foreignKey['table'] === 'users'
                && $foreignKey['from'] === 'user_email'
                && $foreignKey['to'] === 'email'
                && strtoupper($foreignKey['on_update']) === 'CASCADE'
                && strtoupper($foreignKey['on_delete']) === 'RESTRICT'
        );
        if ($userForeignKey === []) {
            throw new RuntimeException('El correo del usuario del retiro debe tener una clave foránea a users.email.');
        }

        $legacyPdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $legacyPdo->exec(<<<'SQL'
            PRAGMA foreign_keys = ON;
            CREATE TABLE users (email TEXT PRIMARY KEY COLLATE NOCASE NOT NULL);
            CREATE TABLE stock_withdrawals (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                product_name TEXT NOT NULL,
                date TEXT NOT NULL,
                quantity REAL NOT NULL,
                reason TEXT NOT NULL
            );
            INSERT INTO stock_withdrawals(product_name, date, quantity, reason)
            VALUES ('Producto anterior', '2026-11-29', 1, 'personal');
            SQL);
        ensureStockWithdrawalUserEmailColumn($legacyPdo);
        ensureStockWithdrawalUserEmailColumn($legacyPdo);
        $legacyWithdrawal = $legacyPdo->query('SELECT id, user_email FROM stock_withdrawals')->fetch();
        $legacyForeignKeys = $legacyPdo->query('PRAGMA foreign_key_list(stock_withdrawals)')->fetchAll();
        if (!$legacyWithdrawal || $legacyWithdrawal['user_email'] !== null
            || !array_filter($legacyForeignKeys, static fn(array $foreignKey): bool => $foreignKey['table'] === 'users'
                && $foreignKey['from'] === 'user_email' && $foreignKey['to'] === 'email')) {
            throw new RuntimeException('La migración debe preservar los retiros existentes y añadir la FK de forma idempotente.');
        }

        $pdo->prepare('INSERT INTO users(email) VALUES (?)')->execute(['retirador@gmail.com']);
        $pdo->prepare('INSERT INTO users(email) VALUES (?)')->execute(['editor@gmail.com']);
        $_SESSION['user_email'] = 'retirador@gmail.com';

        $productName = saveEntity($pdo, 'product', [
            'name' => 'Arroz para retiros',
            'sale_price_usd' => '2,00',
            'fiado_price_usd' => '1,75',
            'initial_stock' => '10',
        ]);
        $personalWithdrawalId = saveEntity($pdo, 'withdrawal', [
            'product_name' => $productName,
            'withdrawal_date' => '2026-11-29',
            'quantity' => '3,5',
            'reason' => 'personal',
        ]);
        if (!is_int($personalWithdrawalId) || abs(availableProductStock($pdo, $productName) - 6.5) > 0.0001) {
            throw new RuntimeException('El retiro por consumo debe descontarse del inventario.');
        }
        if ($pdo->query('SELECT user_email FROM stock_withdrawals WHERE id = ' . $personalWithdrawalId)->fetchColumn() !== 'retirador@gmail.com') {
            throw new RuntimeException('Cada retiro nuevo debe guardar el correo del usuario que lo registra.');
        }

        $giftWithdrawalId = saveEntity($pdo, 'withdrawal', [
            'product_name' => $productName,
            'withdrawal_date' => '2026-11-29',
            'quantity' => '1,5',
            'reason' => 'gift',
        ]);
        if (abs(availableProductStock($pdo, $productName) - 5) > 0.0001) {
            throw new RuntimeException('Los regalos también deben descontarse del inventario.');
        }

        $assertRejected = static function (callable $operation, string $message): void {
            try {
                $operation();
                throw new RuntimeException($message);
            } catch (ApiException) {
            }
        };
        $assertRejected(static fn() => saveEntity($pdo, 'withdrawal', [
            'product_name' => $productName,
            'withdrawal_date' => '2026-11-29',
            'quantity' => '5,1',
            'reason' => 'personal',
        ]), 'No debe permitir retirar más unidades que las disponibles.');
        $assertRejected(static fn() => saveEntity($pdo, 'withdrawal', [
            'product_name' => $productName,
            'withdrawal_date' => '2026-11-29',
            'quantity' => '1',
            'reason' => 'venta',
        ]), 'Solo deben aceptarse los motivos Consumo o Regalo.');
        $assertRejected(static fn() => saveEntity($pdo, 'withdrawal', [
            'id' => $personalWithdrawalId,
            'product_name' => $productName,
            'withdrawal_date' => '2026-11-29',
            'quantity' => '8,6',
            'reason' => 'personal',
        ]), 'No debe permitir editar un retiro para dejar el inventario negativo.');
        if (abs(availableProductStock($pdo, $productName) - 5) > 0.0001) {
            throw new RuntimeException('Una edición rechazada debe revertirse sin cambiar el inventario.');
        }

        $_SESSION['user_email'] = 'editor@gmail.com';
        saveEntity($pdo, 'withdrawal', [
            'id' => $personalWithdrawalId,
            'product_name' => $productName,
            'withdrawal_date' => '2026-11-28',
            'quantity' => '2,5',
            'reason' => 'gift',
        ]);
        if ($pdo->query('SELECT user_email FROM stock_withdrawals WHERE id = ' . $personalWithdrawalId)->fetchColumn() !== 'retirador@gmail.com') {
            throw new RuntimeException('Editar un retiro no debe reemplazar el usuario que lo registró.');
        }
        $withdrawals = dashboardData($pdo)['withdrawals'];
        if (count($withdrawals) !== 2 || $withdrawals[1]['reason'] !== 'gift'
            || $withdrawals[1]['product_name'] !== $productName || $withdrawals[1]['quantity'] != 2.5
            || $withdrawals[1]['withdrawal_date'] !== '2026-11-28') {
            throw new RuntimeException('El historial debe mostrar producto, fecha, cantidad y motivo del retiro.');
        }

        $product = array_values(array_filter(
            dashboardData($pdo)['products'],
            static fn(array $item): bool => $item['name'] === $productName
        ))[0] ?? null;
        if (!$product || (int)$product['can_delete'] !== 0 || abs((float)$product['stock'] - 6) > 0.0001) {
            throw new RuntimeException('El inventario y la protección del producto deben incluir retiros.');
        }
        $assertRejected(static fn() => deleteEntity($pdo, 'product', $productName), 'No debe eliminarse un producto con retiros asociados.');

        $renamedProduct = saveEntity($pdo, 'product', [
            'original_name' => $productName,
            'name' => 'Arroz retirado',
            'sale_price_usd' => '2,00',
            'fiado_price_usd' => '1,75',
        ]);
        if ($renamedProduct !== $productName
            || (int)$pdo->query("SELECT COUNT(*) FROM stock_withdrawals WHERE product_name = " . $pdo->quote($productName))->fetchColumn() !== 2) {
            throw new RuntimeException('Renombrar el producto debe conservar las referencias de los retiros.');
        }

        deleteEntity($pdo, 'withdrawal', $giftWithdrawalId);
        if (abs(availableProductStock($pdo, $renamedProduct) - 7.5) > 0.0001) {
            throw new RuntimeException('Eliminar un retiro debe restaurar la cantidad al inventario.');
        }
        deleteEntity($pdo, 'withdrawal', $personalWithdrawalId);
        if (abs(availableProductStock($pdo, $renamedProduct) - 10) > 0.0001
            || dashboardData($pdo)['withdrawals'] !== []) {
            throw new RuntimeException('Al borrar todos los retiros, se debe restaurar el inventario y vaciar el historial.');
        }

        fwrite(STDOUT, "withdrawals-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';