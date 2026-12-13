<?php
declare(strict_types=1);

putenv('BODEGA_DB_PATH=:memory:');
$_GET['action'] = 'status';
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();

register_shutdown_function(static function (): void {
    $body = ob_get_level() > 0 ? ob_get_clean() : '';

    try {
        $status = json_decode((string)$body, true);
        if (!is_array($status) || ($status['brand_name'] ?? null) !== 'la bodeguita') {
            throw new RuntimeException('El estado inicial debe devolver el nombre predeterminado de la bodega.');
        }

        $pdo = db();
        $settingColumns = array_column($pdo->query('PRAGMA table_info(settings)')->fetchAll(), 'name');
        sort($settingColumns, SORT_STRING);
        if ($settingColumns !== ['name', 'value']
            || (int)$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'app_settings'")->fetchColumn() !== 0) {
            throw new RuntimeException('La configuración debe usar la tabla settings con las columnas name y value.');
        }
        if (getBrandName($pdo) !== 'la bodeguita') {
            throw new RuntimeException('La bodega debe usar su nombre predeterminado al iniciar.');
        }

        $savedName = saveEntity($pdo, 'brand', ['name' => 'Mi Bodega Familiar']);
        if ($savedName !== 'Mi Bodega Familiar' || getBrandName($pdo) !== $savedName) {
            throw new RuntimeException('El nombre personalizado debe guardarse y persistir.');
        }

        try {
            saveEntity($pdo, 'brand', ['name' => '   ']);
            throw new RuntimeException('No debe permitirse un nombre de bodega vacío.');
        } catch (ApiException) {
        }

        try {
            saveEntity($pdo, 'brand', ['name' => str_repeat('A', 81)]);
            throw new RuntimeException('El nombre de bodega debe respetar el máximo de 80 caracteres.');
        } catch (ApiException) {
        }

        $legacyPdo = new PDO('sqlite::memory:');
        $legacyPdo->exec(<<<'SQL'
            CREATE TABLE app_settings (
                setting_key TEXT PRIMARY KEY NOT NULL,
                setting_value TEXT NOT NULL
            );
            INSERT INTO app_settings(setting_key, setting_value) VALUES
                ('brand_name', 'Nombre conservado'),
                ('exchange_rate', '928.5454');
            SQL);
        initializeSqliteSchema($legacyPdo);
        if (getBrandName($legacyPdo) !== 'Nombre conservado'
            || getExchangeRate($legacyPdo) !== 928.5454
            || (int)$legacyPdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'app_settings'")->fetchColumn() !== 0) {
            throw new RuntimeException('La migración debe renombrar la tabla y conservar sus valores existentes.');
        }

        fwrite(STDOUT, "brand-name-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';