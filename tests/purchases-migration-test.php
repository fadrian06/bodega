<?php
declare(strict_types=1);

use App\Migration;

require dirname(__DIR__) . '/vendor/autoload.php';

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys = ON');
foreach (['004_create_products_tables.php', '005_create_suppliers_table.php', '007_create_combos_tables.php'] as $migrationFile) {
    $migration = require dirname(__DIR__) . '/database/migrations/' . $migrationFile;
    $migration->up($pdo);
}

$migration = require dirname(__DIR__) . '/database/migrations/008_create_purchases_tables.php';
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
    'purchases' => ['id', 'supplier_rif', 'date', 'time', 'exchange_rate', 'customer_name', 'vat_usd'],
    'purchase_payments' => ['id', 'purchase_id', 'amount', 'currency', 'exchange_rate', 'paid_at'],
    'purchase_combos' => ['id', 'purchase_id', 'combo_name', 'quantity', 'subtotal', 'currency'],
    'purchase_products' => ['id', 'purchase_id', 'product_name', 'quantity', 'subtotal', 'currency', 'purchase_combo_id'],
];
foreach ($expectedColumns as $table => $columns) {
    $actualColumns = array_column($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if ($actualColumns !== $columns) {
        throw new RuntimeException('La migración debe crear las columnas esperadas de ' . $table . '.');
    }
}

$expectedIndexes = [
    'idx_purchases_date',
    'idx_purchase_combos_purchase',
    'idx_purchase_combos_combo',
    'idx_purchase_products_purchase',
    'idx_purchase_products_purchase_combo',
];
$actualIndexes = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND name LIKE 'idx_%'")
    ->fetchAll(PDO::FETCH_COLUMN);
if (array_diff($expectedIndexes, $actualIndexes) !== []) {
    throw new RuntimeException('La migración debe crear los índices esperados de compras.');
}

$expectedForeignKeys = [
    'purchases' => ['supplier_rif' => ['suppliers', 'rif', 'RESTRICT']],
    'purchase_payments' => ['purchase_id' => ['purchases', 'id', 'CASCADE']],
    'purchase_combos' => [
        'purchase_id' => ['purchases', 'id', 'CASCADE'],
        'combo_name' => ['combos', 'name', 'RESTRICT'],
    ],
    'purchase_products' => [
        'purchase_id' => ['purchases', 'id', 'CASCADE'],
        'product_name' => ['products', 'name', 'RESTRICT'],
        'purchase_combo_id' => ['purchase_combos', 'id', 'CASCADE'],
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

$initializedPdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
initializeSqliteSchema($initializedPdo);
foreach (array_keys($expectedColumns) as $table) {
    $exists = $initializedPdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = " . $initializedPdo->quote($table))
        ->fetchColumn();
    if ($exists === false) {
        throw new RuntimeException('El inicializador debe crear ' . $table . ' mediante la migración.');
    }
}

fwrite(STDOUT, "purchases-migration-test-passed\n");