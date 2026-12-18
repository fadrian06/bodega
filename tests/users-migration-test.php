<?php
declare(strict_types=1);

use App\Migration;

require dirname(__DIR__) . '/vendor/autoload.php';

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys = ON');
$migration = require dirname(__DIR__) . '/database/migrations/002_create_users_table.php';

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

$rolesMigration = require dirname(__DIR__) . '/database/migrations/001_create_roles_tables.php';
$rolesMigration->up($pdo);
$migration->up($pdo);
$migration->up($pdo);

$usersTable = $pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'users'")->fetchColumn();
$roleIndex = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'index' AND name = 'idx_users_role_name'")->fetchColumn();
$foreignKeys = $pdo->query('PRAGMA foreign_key_list(users)')->fetchAll(PDO::FETCH_ASSOC);
if ($usersTable === false || $roleIndex !== 'idx_users_role_name'
    || !array_any($foreignKeys, static fn(array $foreignKey): bool => $foreignKey['table'] === 'roles'
        && $foreignKey['from'] === 'role_name' && $foreignKey['to'] === 'name')) {
    throw new RuntimeException('La migración debe crear users con índice de rol y clave foránea a roles.');
}

$initializedPdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
initializeSqliteSchema($initializedPdo);
$initializedRoleIndex = $initializedPdo->query(
    "SELECT name FROM sqlite_master WHERE type = 'index' AND name = 'idx_users_role_name'"
)->fetchColumn();
if ($initializedRoleIndex !== 'idx_users_role_name') {
    throw new RuntimeException('El inicializador debe crear el índice de users mediante la migración.');
}

fwrite(STDOUT, "users-migration-test-passed\n");