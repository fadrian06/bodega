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
        $newColumns = testTableColumns($pdo, 'suppliers');
        if (isset($newColumns['id']) || isset($newColumns['created_at']) || (int)($newColumns['rif']['pk'] ?? 0) !== 1) {
            throw new RuntimeException('El esquema nuevo de proveedores debe usar rif como clave primaria y no incluir id ni created_at.');
        }

        $data = dashboardData($pdo);
        if (!isset($data['suppliers']) || isset($data['businesses'])) {
            throw new RuntimeException('La API debe exponer los proveedores con la clave suppliers.');
        }
        $supplierRif = saveEntity($pdo, 'supplier', ['name' => 'Proveedor API', 'rif' => 'J-98765432-1']);
        $supplierData = dashboardData($pdo);
        if (($supplierData['suppliers'][0]['rif'] ?? '') !== $supplierRif) {
            throw new RuntimeException('El CRUD debe guardar y devolver la entidad supplier.');
        }
        saveEntity($pdo, 'supplier', ['original_rif' => $supplierRif, 'name' => 'Proveedor actualizado', 'rif' => 'J-12345678-9']);
        deleteEntity($pdo, 'supplier', 'J-12345678-9');
        if ($pdo->query('SELECT COUNT(*) FROM suppliers')->fetchColumn() !== 0) {
            throw new RuntimeException('El CRUD debe editar y eliminar proveedores mediante la entidad supplier.');
        }

        fwrite(STDOUT, "suppliers-schema-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';