<?php
declare(strict_types=1);

require __DIR__ . '/schema-test-helpers.php';

putenv('BODEGA_DB_PATH=:memory:');
$_GET['action'] = 'status';
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();

register_shutdown_function(static function (): void {
    if (ob_get_level() > 0) {
        ob_end_clean();
    }

    try {
        $pdo = db();
        $newColumns = testTableColumns($pdo, 'clients');
        if (isset($newColumns['id']) || isset($newColumns['created_at']) || (int)($newColumns['nickname']['pk'] ?? 0) !== 1) {
            throw new RuntimeException('El esquema nuevo de clientes debe usar nickname como clave primaria y no incluir id ni created_at.');
        }

        fwrite(STDOUT, "clients-schema-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';