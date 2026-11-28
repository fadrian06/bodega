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
        $newColumns = tableColumns($pdo, 'clients');
        if (isset($newColumns['id']) || isset($newColumns['created_at']) || (int)($newColumns['nickname']['pk'] ?? 0) !== 1) {
            throw new RuntimeException('El esquema nuevo de clientes debe usar nickname como clave primaria y no incluir id ni created_at.');
        }

        $existingDatabase = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $existingDatabase->exec('PRAGMA foreign_keys = ON');
        $existingDatabase->exec(<<<'SQL'
            CREATE TABLE clients (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                nickname TEXT NOT NULL UNIQUE COLLATE NOCASE,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE fiados (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                client_id INTEGER NOT NULL REFERENCES clients(id) ON DELETE RESTRICT
            );
            INSERT INTO clients(id, nickname) VALUES (17, 'Cliente conservado');
            INSERT INTO fiados(id, client_id) VALUES (23, 17);
            SQL);

        migrateClientsCreatedAt($existingDatabase);
        $columns = tableColumns($existingDatabase, 'clients');
        $client = $existingDatabase->query('SELECT id, nickname FROM clients')->fetch();
        $fiado = $existingDatabase->query('SELECT client_id FROM fiados')->fetch();
        if (isset($columns['created_at']) || (int)($client['id'] ?? 0) !== 17
            || ($client['nickname'] ?? '') !== 'Cliente conservado' || (int)($fiado['client_id'] ?? 0) !== 17
            || $existingDatabase->query('PRAGMA foreign_key_check')->fetchAll()) {
            throw new RuntimeException('La migración debe quitar created_at y conservar clientes y sus fiados.');
        }

        fwrite(STDOUT, "clients-schema-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';