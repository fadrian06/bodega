<?php
declare(strict_types=1);

use App\Migration;

require dirname(__DIR__) . '/vendor/autoload.php';

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys = ON');
$migration = require dirname(__DIR__) . '/database/migrations/001_create_roles_tables.php';

if (!$migration instanceof Migration) {
    throw new RuntimeException('La migración debe devolver una instancia anónima de App\Migration.');
}

$reflection = new ReflectionClass($migration);
if (!$reflection->isReadOnly()) {
    throw new RuntimeException('La clase anónima de la migración debe ser readonly.');
}
if ($reflection->getMethod('up')->getAttributes(Override::class) === []) {
    throw new RuntimeException('El método up debe declarar el atributo Override.');
}

$migration->up($pdo);

$tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name IN ('roles', 'role_permissions')")
    ->fetchAll(PDO::FETCH_COLUMN);
if (count($tables) !== 2) {
    throw new RuntimeException('La migración debe crear las tablas roles y role_permissions.');
}

$adminRole = $pdo->query("SELECT name, is_system FROM roles WHERE name = 'Administrador'")->fetch();
$adminPermissions = $pdo->query("SELECT permission FROM role_permissions WHERE role_name = 'Administrador'")
    ->fetchAll(PDO::FETCH_COLUMN);
if (!$adminRole || (int)$adminRole['is_system'] !== 1
    || count($adminPermissions) !== count(rolePermissionCatalog())
    || array_diff(array_keys(rolePermissionCatalog()), $adminPermissions) !== []) {
    throw new RuntimeException('La migración debe crear el Administrador protegido con todos sus permisos.');
}

$migration->up($pdo);
$adminRoleCount = (int)$pdo->query("SELECT COUNT(*) FROM roles WHERE name = 'Administrador'")->fetchColumn();
$adminPermissions = $pdo->query("SELECT permission FROM role_permissions WHERE role_name = 'Administrador'")
    ->fetchAll(PDO::FETCH_COLUMN);
if ($adminRoleCount !== 1 || count($adminPermissions) !== count(rolePermissionCatalog())
    || array_diff(array_keys(rolePermissionCatalog()), $adminPermissions) !== []) {
    throw new RuntimeException('La migración debe poder ejecutarse varias veces sin duplicar roles ni permisos.');
}

$pdo->exec("INSERT INTO roles(name) VALUES ('Cajero')");
$pdo->exec("INSERT INTO role_permissions(role_name, permission) VALUES ('Cajero', 'sales')");
$pdo->exec("DELETE FROM roles WHERE name = 'Cajero'");
if ((int)$pdo->query("SELECT COUNT(*) FROM role_permissions WHERE role_name = 'Cajero'")->fetchColumn() !== 0) {
    throw new RuntimeException('Al eliminar un rol deben eliminarse sus permisos asociados.');
}

$initializedPdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
initializeSqliteSchema($initializedPdo);
$tableCreationOrder = $initializedPdo->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY rowid")
    ->fetchAll(PDO::FETCH_COLUMN);
$rolesPosition = array_search('roles', $tableCreationOrder, true);
$rolePermissionsPosition = array_search('role_permissions', $tableCreationOrder, true);
$usersPosition = array_search('users', $tableCreationOrder, true);
if ($rolesPosition === false || $rolePermissionsPosition === false || $usersPosition === false
    || $rolesPosition >= $usersPosition || $rolePermissionsPosition >= $usersPosition) {
    throw new RuntimeException('Las migraciones deben ejecutarse antes de crear tablas dependientes como users.');
}

fwrite(STDOUT, "roles-migration-test-passed\n");