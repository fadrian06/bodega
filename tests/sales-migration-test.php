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

$migration = require dirname(__DIR__) . '/database/migrations/013_create_sales_tables.php';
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
    'sales' => ['id', 'date', 'client_nickname'],
    'sale_payments' => ['id', 'sale_id', 'amount', 'currency', 'exchange_rate', 'paid_at'],
    'sale_products' => ['id', 'sale_id', 'product_name', 'quantity', 'unit_price_usd'],
    'sale_combos' => ['id', 'sale_id', 'combo_name', 'quantity', 'unit_price_usd'],
    'sale_combo_products' => ['sale_combo_id', 'product_name', 'quantity'],
];
foreach ($expectedColumns as $table => $columns) {
    $actualColumns = array_column($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if ($actualColumns !== $columns) {
        throw new RuntimeException('La migración debe crear las columnas esperadas de ' . $table . '.');
    }
}

$expectedIndexes = [
    'idx_sales_date',
    'idx_sales_client',
    'idx_sale_payments_sale',
    'idx_sale_products_sale',
    'idx_sale_products_product',
    'idx_sale_combos_sale',
    'idx_sale_combos_combo',
    'idx_sale_combo_products_product',
];
$actualIndexes = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND name LIKE 'idx_%'")
    ->fetchAll(PDO::FETCH_COLUMN);
if (array_diff($expectedIndexes, $actualIndexes) !== []) {
    throw new RuntimeException('La migración debe crear los índices esperados de ventas.');
}

$expectedForeignKeys = [
    'sales' => ['client_nickname' => ['clients', 'nickname', 'RESTRICT']],
    'sale_payments' => ['sale_id' => ['sales', 'id', 'CASCADE']],
    'sale_products' => [
        'sale_id' => ['sales', 'id', 'CASCADE'],
        'product_name' => ['products', 'name', 'RESTRICT'],
    ],
    'sale_combos' => [
        'sale_id' => ['sales', 'id', 'CASCADE'],
        'combo_name' => ['combos', 'name', 'RESTRICT'],
    ],
    'sale_combo_products' => [
        'sale_combo_id' => ['sale_combos', 'id', 'CASCADE'],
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

$pdo->prepare('INSERT INTO products (code, name) VALUES (?, ?)')->execute(['sales-test-product', 'Producto prueba venta']);
$pdo->prepare('INSERT INTO clients (nickname) VALUES (?)')->execute(['Cliente prueba ventas']);
$pdo->prepare('INSERT INTO combos (name) VALUES (?)')->execute(['Combo prueba ventas']);
$pdo->prepare('INSERT INTO combo_products (combo_name, product_name, quantity) VALUES (?, ?, ?)')
    ->execute(['Combo prueba ventas', 'Producto prueba venta', 2]);
$pdo->prepare('INSERT INTO sales (date, client_nickname) VALUES (?, ?)')
    ->execute(['2026-12-18', 'Cliente prueba ventas']);
$saleId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO sale_payments (sale_id, amount, currency, exchange_rate) VALUES (?, ?, ?, ?)')
    ->execute([$saleId, 5, 'USD', 1]);
$pdo->prepare('INSERT INTO sale_products (sale_id, product_name, quantity, unit_price_usd) VALUES (?, ?, ?, ?)')
    ->execute([$saleId, 'Producto prueba venta', 1, 5]);
$pdo->prepare('INSERT INTO sale_combos (sale_id, combo_name, quantity, unit_price_usd) VALUES (?, ?, ?, ?)')
    ->execute([$saleId, 'Combo prueba ventas', 1, 8]);
$saleComboId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO sale_combo_products (sale_combo_id, product_name, quantity) VALUES (?, ?, ?)')
    ->execute([$saleComboId, 'Producto prueba venta', 2]);

$pdo->prepare('DELETE FROM sales WHERE id = ?')->execute([$saleId]);
foreach (['sale_payments', 'sale_products', 'sale_combos', 'sale_combo_products'] as $table) {
    if ((int)$pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn() !== 0) {
        throw new RuntimeException('Eliminar una venta debe eliminar sus registros asociados en ' . $table . '.');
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

fwrite(STDOUT, "sales-migration-test-passed\n");