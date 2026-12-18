<?php
declare(strict_types=1);

use App\Migration;

require dirname(__DIR__) . '/vendor/autoload.php';

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys = ON');
$productsMigration = require dirname(__DIR__) . '/database/migrations/004_create_products_tables.php';
$productsMigration->up($pdo);
$migration = require dirname(__DIR__) . '/database/migrations/007_create_combos_tables.php';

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

$comboColumns = array_column($pdo->query('PRAGMA table_info(combos)')->fetchAll(PDO::FETCH_ASSOC), 'name');
$comboProductColumns = array_column($pdo->query('PRAGMA table_info(combo_products)')->fetchAll(PDO::FETCH_ASSOC), 'name');
$comboProductIndexes = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'combo_products'")
    ->fetchAll(PDO::FETCH_COLUMN);
$foreignKeys = $pdo->query('PRAGMA foreign_key_list(combo_products)')->fetchAll(PDO::FETCH_ASSOC);
$comboForeignKey = array_values(array_filter(
    $foreignKeys,
    static fn(array $foreignKey): bool => $foreignKey['table'] === 'combos'
        && $foreignKey['from'] === 'combo_name' && $foreignKey['to'] === 'name'
        && strtoupper((string)$foreignKey['on_delete']) === 'CASCADE'
))[0] ?? null;
$productForeignKey = array_values(array_filter(
    $foreignKeys,
    static fn(array $foreignKey): bool => $foreignKey['table'] === 'products'
        && $foreignKey['from'] === 'product_name' && $foreignKey['to'] === 'name'
        && strtoupper((string)$foreignKey['on_delete']) === 'RESTRICT'
))[0] ?? null;

if ($comboColumns !== ['name', 'sale_price_usd', 'fiado_price_usd', 'available_to_customers']
    || $comboProductColumns !== ['combo_name', 'product_name', 'quantity']
    || !in_array('idx_combo_products_product', $comboProductIndexes, true)
    || $comboForeignKey === null || $productForeignKey === null) {
    throw new RuntimeException('La migración debe crear combos, combo_products, su índice y claves foráneas.');
}

$initializedPdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
initializeSqliteSchema($initializedPdo);
$initializedTables = $initializedPdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")
    ->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('combos', $initializedTables, true) || !in_array('combo_products', $initializedTables, true)
    || !in_array('fiado_combos', $initializedTables, true)) {
    throw new RuntimeException('El inicializador debe ejecutar la migración de combos y conservar las tablas de combos de fiados.');
}

fwrite(STDOUT, "combos-migration-test-passed\n");