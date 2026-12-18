<?php
declare(strict_types=1);

use App\Migration;

require dirname(__DIR__) . '/vendor/autoload.php';

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys = ON');
$migration = require dirname(__DIR__) . '/database/migrations/006_create_clients_table.php';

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

$clientColumns = $pdo->query('PRAGMA table_info(clients)')->fetchAll(PDO::FETCH_ASSOC);
$clientColumnNames = array_column($clientColumns, 'name');
$nicknameColumn = array_values(array_filter(
    $clientColumns,
    static fn(array $column): bool => $column['name'] === 'nickname'
))[0] ?? null;
if ($clientColumnNames !== ['nickname', 'pricing_mode'] || (int)($nicknameColumn['pk'] ?? 0) !== 1) {
    throw new RuntimeException('La migración debe crear clients con nickname como clave primaria y pricing_mode.');
}

$initializedPdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
initializeSqliteSchema($initializedPdo);
$fiadoClientForeignKey = array_values(array_filter(
    $initializedPdo->query('PRAGMA foreign_key_list(fiados)')->fetchAll(PDO::FETCH_ASSOC),
    static fn(array $foreignKey): bool => $foreignKey['table'] === 'clients'
        && $foreignKey['from'] === 'client_nickname' && $foreignKey['to'] === 'nickname'
        && strtoupper((string)$foreignKey['on_delete']) === 'RESTRICT'
))[0] ?? null;
$saleClientForeignKey = array_values(array_filter(
    $initializedPdo->query('PRAGMA foreign_key_list(sales)')->fetchAll(PDO::FETCH_ASSOC),
    static fn(array $foreignKey): bool => $foreignKey['table'] === 'clients'
        && $foreignKey['from'] === 'client_nickname' && $foreignKey['to'] === 'nickname'
        && strtoupper((string)$foreignKey['on_delete']) === 'RESTRICT'
))[0] ?? null;
if ($fiadoClientForeignKey === null || $saleClientForeignKey === null) {
    throw new RuntimeException('El inicializador debe crear clients mediante la migración antes de las tablas que la referencian.');
}

fwrite(STDOUT, "clients-migration-test-passed\n");