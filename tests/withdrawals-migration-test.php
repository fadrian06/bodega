<?php
declare(strict_types=1);

use App\Migration;

require dirname(__DIR__) . '/vendor/autoload.php';

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys = ON');
foreach (['001_create_roles_tables.php', '002_create_users_table.php', '004_create_products_tables.php', '007_create_combos_tables.php'] as $migrationFile) {
    $migration = require dirname(__DIR__) . '/database/migrations/' . $migrationFile;
    $migration->up($pdo);
}

$migration = require dirname(__DIR__) . '/database/migrations/012_create_withdrawals_tables.php';
if (!$migration instanceof Migration) {
    throw new RuntimeException('La migración debe devolver una instancia anónima de App\\Migration.');
}

$reflection = new ReflectionClass($migration);
if (!$reflection->isReadOnly()) {
    throw new RuntimeException('La clase anónima de la migración debe ser readonly.');
}
if ($reflection->getMethod('up')->getAttributes(Override::class) === []) {
    throw new RuntimeException('El método up debe declarar el atributo Override.');
}

$migration->up($pdo);
$migration->up($pdo);

$expectedColumns = [
    'withdrawals' => ['id', 'date', 'reason', 'user_email'],
    'withdrawal_combos' => ['id', 'withdrawal_id', 'combo_name', 'quantity', 'sale_price_usd'],
    'withdrawal_combo_products' => ['withdrawal_combo_id', 'product_name', 'quantity'],
    'withdrawal_products' => ['id', 'withdrawal_id', 'product_name', 'quantity', 'sale_price_usd'],
];
foreach ($expectedColumns as $table => $columns) {
    $actualColumns = array_column($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if ($actualColumns !== $columns) {
        throw new RuntimeException('La migración debe crear las columnas esperadas de ' . $table . '.');
    }
}

$expectedIndexes = [
    'idx_withdrawals_date',
    'idx_withdrawals_user_email',
    'idx_withdrawal_combos_withdrawal',
    'idx_withdrawal_combos_combo',
    'idx_withdrawal_combo_products_product',
    'idx_withdrawal_products_withdrawal',
    'idx_withdrawal_products_product',
];
$actualIndexes = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND name LIKE 'idx_%'")
    ->fetchAll(PDO::FETCH_COLUMN);
if (array_diff($expectedIndexes, $actualIndexes) !== []) {
    throw new RuntimeException('La migración debe crear los índices esperados de retiros.');
}

$expectedForeignKeys = [
    'withdrawals' => ['user_email' => ['users', 'email', 'RESTRICT']],
    'withdrawal_combos' => [
        'withdrawal_id' => ['withdrawals', 'id', 'CASCADE'],
        'combo_name' => ['combos', 'name', 'RESTRICT'],
    ],
    'withdrawal_combo_products' => [
        'withdrawal_combo_id' => ['withdrawal_combos', 'id', 'CASCADE'],
        'product_name' => ['products', 'name', 'RESTRICT'],
    ],
    'withdrawal_products' => [
        'withdrawal_id' => ['withdrawals', 'id', 'CASCADE'],
        'product_name' => ['products', 'name', 'RESTRICT'],
    ],
];
foreach ($expectedForeignKeys as $table => $foreignKeys) {
    $actualForeignKeys = $pdo->query('PRAGMA foreign_key_list(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($foreignKeys as $column => [$referencedTable, $referencedColumn, $onDelete]) {
        $foreignKey = array_values(array_filter(
            $actualForeignKeys,
            static fn(array $candidate): bool => $candidate['from'] === $column
                && $candidate['table'] === $referencedTable && $candidate['to'] === $referencedColumn
                && strtoupper((string)$candidate['on_delete']) === $onDelete
        ))[0] ?? null;
        if ($foreignKey === null) {
            throw new RuntimeException('La clave foránea ' . $table . '.' . $column . ' no coincide con lo esperado.');
        }
    }
}

$pdo->prepare('INSERT INTO products (code, name) VALUES (?, ?)')->execute(['withdrawal-test-product', 'Producto prueba retiro']);
$pdo->prepare('INSERT INTO combos (name) VALUES (?)')->execute(['Combo prueba retiro']);
$pdo->prepare('INSERT INTO combo_products (combo_name, product_name, quantity) VALUES (?, ?, ?)')
    ->execute(['Combo prueba retiro', 'Producto prueba retiro', 2]);
$pdo->prepare('INSERT INTO withdrawals (date, reason) VALUES (?, ?)')->execute(['2026-12-18', 'gift']);
$withdrawalId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO withdrawal_products (withdrawal_id, product_name, quantity) VALUES (?, ?, ?)')
    ->execute([$withdrawalId, 'Producto prueba retiro', 1]);
$pdo->prepare('INSERT INTO withdrawal_combos (withdrawal_id, combo_name, quantity) VALUES (?, ?, ?)')
    ->execute([$withdrawalId, 'Combo prueba retiro', 1]);
$withdrawalComboId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO withdrawal_combo_products (withdrawal_combo_id, product_name, quantity) VALUES (?, ?, ?)')
    ->execute([$withdrawalComboId, 'Producto prueba retiro', 2]);

$pdo->prepare('DELETE FROM withdrawals WHERE id = ?')->execute([$withdrawalId]);
foreach (['withdrawal_products', 'withdrawal_combos', 'withdrawal_combo_products'] as $table) {
    if ((int)$pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn() !== 0) {
        throw new RuntimeException('Eliminar un retiro debe eliminar sus registros asociados en ' . $table . '.');
    }
}

$initializedPdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
initializeSqliteSchema($initializedPdo);
foreach (array_keys($expectedColumns) as $table) {
    $exists = $initializedPdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = " . $initializedPdo->quote($table))
        ->fetchColumn();
    if ($exists === false) {
        throw new RuntimeException('El inicializador debe crear ' . $table . ' mediante la migración.');
    }
}

fwrite(STDOUT, "withdrawals-migration-test-passed\n");