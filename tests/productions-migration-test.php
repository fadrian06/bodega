<?php
declare(strict_types=1);

use App\Migration;

require dirname(__DIR__) . '/vendor/autoload.php';

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys = ON');
$productMigration = require dirname(__DIR__) . '/database/migrations/004_create_products_tables.php';
$productMigration->up($pdo);

$productionMigration = require dirname(__DIR__) . '/database/migrations/010_create_productions_tables.php';
$recipeMigration = require dirname(__DIR__) . '/database/migrations/011_create_recipes_tables.php';
foreach ([$productionMigration, $recipeMigration] as $migration) {
    if (!$migration instanceof Migration) {
        throw new RuntimeException('Cada migración debe devolver una instancia anónima de App\\Migration.');
    }

    $reflection = new ReflectionClass($migration);
    if (!$reflection->isReadOnly()) {
        throw new RuntimeException('Las clases anónimas de las migraciones deben ser readonly.');
    }
    if ($reflection->getMethod('up')->getAttributes(Override::class) === []) {
        throw new RuntimeException('El método up debe declarar el atributo Override.');
    }
}

$productionMigration->up($pdo);
$productionMigration->up($pdo);
foreach (['recipes', 'recipe_inputs'] as $table) {
    if ($pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = " . $pdo->quote($table))->fetchColumn() !== false) {
        throw new RuntimeException('La migración de producciones no debe crear tablas de recetas.');
    }
}

$recipeMigration->up($pdo);
$recipeMigration->up($pdo);

$expectedColumns = [
    'productions' => ['id', 'product_name', 'date', 'quantity'],
    'production_inputs' => ['production_id', 'product_name', 'quantity', 'unit_cost_usd'],
    'recipes' => ['product_name'],
    'recipe_inputs' => ['recipe_product_name', 'input_product_name', 'quantity'],
];
foreach ($expectedColumns as $table => $columns) {
    $actualColumns = array_column($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll(PDO::FETCH_ASSOC), 'name');
    if ($actualColumns !== $columns) {
        throw new RuntimeException('La migración debe crear las columnas esperadas de ' . $table . '.');
    }
}

$expectedIndexes = [
    'idx_productions_date',
    'idx_productions_product',
    'idx_production_inputs_product',
    'idx_recipe_inputs_product',
];
$actualIndexes = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND name LIKE 'idx_%'")
    ->fetchAll(PDO::FETCH_COLUMN);
if (array_diff($expectedIndexes, $actualIndexes) !== []) {
    throw new RuntimeException('La migración debe crear los índices esperados de producción.');
}

$expectedForeignKeys = [
    'productions' => ['product_name' => ['products', 'name', 'RESTRICT']],
    'production_inputs' => [
        'production_id' => ['productions', 'id', 'CASCADE'],
        'product_name' => ['products', 'name', 'RESTRICT'],
    ],
    'recipes' => ['product_name' => ['products', 'name', 'CASCADE']],
    'recipe_inputs' => [
        'recipe_product_name' => ['recipes', 'product_name', 'CASCADE'],
        'input_product_name' => ['products', 'name', 'RESTRICT'],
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

$pdo->prepare('INSERT INTO products (code, name) VALUES (?, ?)')->execute(['production-output', 'Producto producido']);
$pdo->prepare('INSERT INTO products (code, name) VALUES (?, ?)')->execute(['production-input', 'Insumo de producción']);
$pdo->prepare('INSERT INTO productions (product_name, date, quantity) VALUES (?, ?, ?)')
    ->execute(['Producto producido', '2026-12-18', 2]);
$productionId = (int)$pdo->lastInsertId();
$pdo->prepare('INSERT INTO production_inputs (production_id, product_name, quantity, unit_cost_usd) VALUES (?, ?, ?, ?)')
    ->execute([$productionId, 'Insumo de producción', 3, 1.5]);
$pdo->prepare('INSERT INTO recipes (product_name) VALUES (?)')->execute(['Producto producido']);
$pdo->prepare('INSERT INTO recipe_inputs (recipe_product_name, input_product_name, quantity) VALUES (?, ?, ?)')
    ->execute(['Producto producido', 'Insumo de producción', 3]);

$pdo->prepare('DELETE FROM productions WHERE id = ?')->execute([$productionId]);
if ((int)$pdo->query('SELECT COUNT(*) FROM production_inputs')->fetchColumn() !== 0) {
    throw new RuntimeException('Eliminar una producción debe eliminar sus insumos asociados.');
}
$pdo->prepare('DELETE FROM recipes WHERE product_name = ?')->execute(['Producto producido']);
if ((int)$pdo->query('SELECT COUNT(*) FROM recipe_inputs')->fetchColumn() !== 0) {
    throw new RuntimeException('Eliminar una receta debe eliminar sus insumos asociados.');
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

fwrite(STDOUT, "productions-migration-test-passed\n");