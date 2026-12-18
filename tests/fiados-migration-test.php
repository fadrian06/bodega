<?php
declare(strict_types=1);

use App\Migration;

require dirname(__DIR__) . '/vendor/autoload.php';

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys = ON');
foreach (['004_create_products_tables.php', '006_create_clients_table.php', '007_create_combos_tables.php'] as $migrationFile) {
    $migration = require dirname(__DIR__) . '/database/migrations/' . $migrationFile;
    $migration->up($pdo);
}

$migration = require dirname(__DIR__) . '/database/migrations/009_create_fiados_tables.php';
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
    'fiados' => ['id', 'client_nickname', 'date'],
    'fiado_products' => ['id', 'fiado_id', 'product_name', 'quantity', 'product_fiado_price_usd'],
    'fiado_payments' => ['id', 'fiado_id', 'amount', 'currency', 'exchange_rate', 'paid_at'],
    'fiado_combos' => ['id', 'fiado_id', 'combo_name', 'quantity', 'combo_fiado_price_usd'],
    'fiado_combo_products' => ['fiado_combo_item_id', 'product_name', 'quantity'],
];
foreach ($expectedColumns as $table => $columns) {
    $actualColumns = array_column($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if ($actualColumns !== $columns) {
        throw new RuntimeException('La migración debe crear las columnas esperadas de ' . $table . '.');
    }
}

$expectedIndexes = [
    'idx_fiados_date',
    'idx_fiado_combos_fiado',
    'idx_fiado_combos_combo',
    'idx_fiado_combo_products_product',
];
$actualIndexes = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND name LIKE 'idx_%'")
    ->fetchAll(PDO::FETCH_COLUMN);
if (array_diff($expectedIndexes, $actualIndexes) !== []) {
    throw new RuntimeException('La migración debe crear los índices esperados de fiados.');
}

$expectedForeignKeys = [
    'fiados' => ['client_nickname' => ['clients', 'nickname', 'RESTRICT']],
    'fiado_products' => [
        'fiado_id' => ['fiados', 'id', 'CASCADE'],
        'product_name' => ['products', 'name', 'RESTRICT'],
    ],
    'fiado_payments' => ['fiado_id' => ['fiados', 'id', 'CASCADE']],
    'fiado_combos' => [
        'fiado_id' => ['fiados', 'id', 'CASCADE'],
        'combo_name' => ['combos', 'name', 'RESTRICT'],
    ],
    'fiado_combo_products' => [
        'fiado_combo_item_id' => ['fiado_combos', 'id', 'CASCADE'],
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

$pdo->prepare('INSERT INTO clients (nickname) VALUES (?)')->execute(['Cliente prueba migración fiados']);
$pdo->prepare('INSERT INTO products (code, name) VALUES (?, ?)')->execute(['fiados-test-product', 'Producto prueba migración fiados']);
$pdo->prepare('INSERT INTO combos (name) VALUES (?)')->execute(['Combo prueba migración fiados']);
$pdo->prepare('INSERT INTO combo_products (combo_name, product_name, quantity) VALUES (?, ?, ?)')
    ->execute(['Combo prueba migración fiados', 'Producto prueba migración fiados', 2]);
$pdo->prepare('INSERT INTO fiados (client_nickname, date) VALUES (?, ?)')
    ->execute(['Cliente prueba migración fiados', '2026-12-18']);
$fiadoId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO fiado_products (fiado_id, product_name, quantity, product_fiado_price_usd) VALUES (?, ?, ?, ?)')
    ->execute([$fiadoId, 'Producto prueba migración fiados', 1, 3]);
$pdo->prepare('INSERT INTO fiado_payments (fiado_id, amount, currency, exchange_rate) VALUES (?, ?, ?, ?)')
    ->execute([$fiadoId, 1, 'USD', 1]);
$pdo->prepare('INSERT INTO fiado_combos (fiado_id, combo_name, quantity, combo_fiado_price_usd) VALUES (?, ?, ?, ?)')
    ->execute([$fiadoId, 'Combo prueba migración fiados', 1, 5]);
$fiadoComboId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO fiado_combo_products (fiado_combo_item_id, product_name, quantity) VALUES (?, ?, ?)')
    ->execute([$fiadoComboId, 'Producto prueba migración fiados', 2]);

$pdo->prepare('DELETE FROM fiados WHERE id = ?')->execute([$fiadoId]);
foreach (['fiado_products', 'fiado_payments', 'fiado_combos', 'fiado_combo_products'] as $table) {
    if ((int)$pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn() !== 0) {
        throw new RuntimeException('Eliminar un fiado debe eliminar sus registros relacionados en ' . $table . '.');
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

fwrite(STDOUT, "fiados-migration-test-passed\n");