<?php
declare(strict_types=1);

use App\Migration;

require dirname(__DIR__) . '/vendor/autoload.php';

$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$migration = require dirname(__DIR__) . '/database/migrations/003_create_settings_table.php';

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
$settingColumns = array_column($pdo->query('PRAGMA table_info(settings)')->fetchAll(), 'name');
sort($settingColumns, SORT_STRING);
$brandName = $pdo->query("SELECT value FROM settings WHERE name = 'brand_name'")->fetchColumn();
if ($settingColumns !== ['name', 'value'] || $brandName !== 'la bodeguita') {
    throw new RuntimeException('La migración debe crear settings y establecer el nombre predeterminado de la bodega.');
}
$exchangeRate = $pdo->query("SELECT value FROM settings WHERE name = 'exchange_rate'")->fetchColumn();
if ($exchangeRate !== false && (!is_numeric($exchangeRate) || (float)$exchangeRate <= 0)) {
    throw new RuntimeException('La migración debe guardar una tasa BCV positiva cuando el servicio esté disponible.');
}

$pdo->prepare("UPDATE settings SET value = ? WHERE name = 'brand_name'")->execute(['Bodega personalizada']);
$pdo->prepare("INSERT OR REPLACE INTO settings(name, value) VALUES ('exchange_rate', ?)")->execute(['999.99']);
$migration->up($pdo);
if ($pdo->query("SELECT value FROM settings WHERE name = 'brand_name'")->fetchColumn() !== 'Bodega personalizada'
    || $pdo->query("SELECT value FROM settings WHERE name = 'exchange_rate'")->fetchColumn() !== '999.99') {
    throw new RuntimeException('La migración no debe sobrescribir los valores de configuración ya guardados.');
}

$initializedPdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
initializeSqliteSchema($initializedPdo);
$initializedExchangeRate = $initializedPdo->query("SELECT value FROM settings WHERE name = 'exchange_rate'")->fetchColumn();
if ($initializedPdo->query("SELECT value FROM settings WHERE name = 'brand_name'")->fetchColumn() !== 'la bodeguita'
    || ($initializedExchangeRate !== false && (!is_numeric($initializedExchangeRate) || (float)$initializedExchangeRate <= 0))) {
    throw new RuntimeException('El inicializador debe crear settings y establecer valores predeterminados válidos.');
}

fwrite(STDOUT, "settings-migration-test-passed\n");