<?php
declare(strict_types=1);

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
        $newColumns = tableColumns($pdo, 'suppliers');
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

        $existingDatabase = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $existingDatabase->exec('PRAGMA foreign_keys = ON');
        $existingDatabase->exec(<<<'SQL'
            CREATE TABLE suppliers (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                rif TEXT NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE purchases (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                business_id INTEGER NOT NULL REFERENCES suppliers(id) ON DELETE RESTRICT
            );
            INSERT INTO suppliers(id, name, rif) VALUES (17, 'Proveedor conservado', 'J-12345678-9');
            INSERT INTO purchases(id, business_id) VALUES (23, 17);
            SQL);

        migrateSuppliersCreatedAt($existingDatabase);
        $columns = tableColumns($existingDatabase, 'suppliers');
        $supplier = $existingDatabase->query('SELECT id, name, rif FROM suppliers')->fetch();
        $purchase = $existingDatabase->query('SELECT business_id FROM purchases')->fetch();
        if (isset($columns['created_at']) || (int)($supplier['id'] ?? 0) !== 17
            || ($supplier['name'] ?? '') !== 'Proveedor conservado' || ($supplier['rif'] ?? '') !== 'J-12345678-9'
            || (int)($purchase['business_id'] ?? 0) !== 17
            || $existingDatabase->query('PRAGMA foreign_key_check')->fetchAll()) {
            throw new RuntimeException('La migración debe quitar created_at y conservar proveedores y compras.');
        }

        fwrite(STDOUT, "suppliers-schema-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';