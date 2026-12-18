<?php
declare(strict_types=1);

use App\Migration;

require dirname(__DIR__) . '/vendor/autoload.php';

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys = ON');
$migration = require dirname(__DIR__) . '/database/migrations/004_create_products_tables.php';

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

$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name IN ('categories', 'brands', 'products')")
    ->fetchAll(PDO::FETCH_COLUMN);
$productColumns = array_column($pdo->query('PRAGMA table_info(products)')->fetchAll(), 'name');
$productIndexes = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'products'")
    ->fetchAll(PDO::FETCH_COLUMN);
$foreignKeys = $pdo->query('PRAGMA foreign_key_list(products)')->fetchAll(PDO::FETCH_ASSOC);
$categoryForeignKey = array_values(array_filter(
    $foreignKeys,
    static fn(array $foreignKey): bool => $foreignKey['table'] === 'categories'
        && $foreignKey['from'] === 'category_name' && $foreignKey['to'] === 'name'
        && strtoupper((string)$foreignKey['on_delete']) === 'SET NULL'
))[0] ?? null;
$brandForeignKey = array_values(array_filter(
    $foreignKeys,
    static fn(array $foreignKey): bool => $foreignKey['table'] === 'brands'
        && $foreignKey['from'] === 'brand_name' && $foreignKey['to'] === 'name'
        && strtoupper((string)$foreignKey['on_delete']) === 'SET NULL'
))[0] ?? null;

if (count($tables) !== 3 || !in_array('code', $productColumns, true) || !in_array('name', $productColumns, true)
    || !in_array('initial_stock', $productColumns, true) || !in_array('brand_name', $productColumns, true)
    || !in_array('idx_products_category_name', $productIndexes, true)
    || !in_array('idx_products_brand_name', $productIndexes, true)
    || $categoryForeignKey === null || $brandForeignKey === null) {
    throw new RuntimeException('La migración debe crear categorías, marcas, productos, sus índices y claves foráneas.');
}

$initializedPdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
initializeSqliteSchema($initializedPdo);
$initializedTables = $initializedPdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")
    ->fetchAll(PDO::FETCH_COLUMN);
$initializedIndexes = $initializedPdo->query("SELECT name FROM sqlite_master WHERE type = 'index'")
    ->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('products', $initializedTables, true) || !in_array('fiado_products', $initializedTables, true)
    || !in_array('idx_products_category_name', $initializedIndexes, true)) {
    throw new RuntimeException('El inicializador debe ejecutar la migración antes de crear tablas dependientes de productos.');
}

fwrite(STDOUT, "products-migration-test-passed\n");