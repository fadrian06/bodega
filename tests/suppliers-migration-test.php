<?php
declare(strict_types=1);

use App\Migration;

require dirname(__DIR__) . '/vendor/autoload.php';

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys = ON');
$migration = require dirname(__DIR__) . '/database/migrations/005_create_suppliers_table.php';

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

$supplierColumns = $pdo->query('PRAGMA table_info(suppliers)')->fetchAll(PDO::FETCH_ASSOC);
$supplierColumnNames = array_column($supplierColumns, 'name');
$rifColumn = array_values(array_filter(
    $supplierColumns,
    static fn(array $column): bool => $column['name'] === 'rif'
))[0] ?? null;
if ($supplierColumnNames !== ['rif', 'name'] || (int)($rifColumn['pk'] ?? 0) !== 1) {
    throw new RuntimeException('La migración debe crear suppliers con rif como clave primaria y name.');
}

$initializedPdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
initializeSqliteSchema($initializedPdo);
$purchaseSupplierForeignKey = array_values(array_filter(
    $initializedPdo->query('PRAGMA foreign_key_list(purchases)')->fetchAll(PDO::FETCH_ASSOC),
    static fn(array $foreignKey): bool => $foreignKey['table'] === 'suppliers'
        && $foreignKey['from'] === 'supplier_rif' && $foreignKey['to'] === 'rif'
        && strtoupper((string)$foreignKey['on_delete']) === 'RESTRICT'
))[0] ?? null;
if ($purchaseSupplierForeignKey === null) {
    throw new RuntimeException('El inicializador debe crear suppliers mediante la migración antes de las tablas que la referencian.');
}

fwrite(STDOUT, "suppliers-migration-test-passed\n");