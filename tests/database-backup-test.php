<?php
declare(strict_types=1);

use App\ApiException;

putenv('BODEGA_DB_PATH=:memory:');
putenv('BODEGA_DB_DRIVER=sqlite');
putenv('BODEGA_DB_DSN=sqlite::memory:');
$_GET['action'] = 'status';
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();

register_shutdown_function(static function (): void {
    if (ob_get_level() > 0) {
        ob_end_clean();
    }

    try {
        $pdo = db();
        $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute(['Cliente del respaldo']);
        $pdo->prepare('INSERT INTO users(email, role_name, is_active) VALUES (?, ?, ?)')->execute(['respaldo@example.com', 'Administrador', 1]);
        $pdo->exec('CREATE TABLE backup_unrelated (value TEXT NOT NULL)');
        $pdo->exec("INSERT INTO backup_unrelated(value) VALUES ('dato ajeno')");
        $original = createDatabaseBackup($pdo);
        if (array_key_exists('backup_unrelated', $original['tables'])) {
            throw new RuntimeException('El respaldo no debe incluir tablas ajenas a la aplicación.');
        }

        $pdo->prepare("UPDATE settings SET value = ? WHERE name = 'brand_name'")->execute(['Bodega modificada']);
        $pdo->prepare('DELETE FROM clients WHERE nickname = ?')->execute(['Cliente del respaldo']);
        $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute(['Cliente nuevo']);
        restoreDatabaseBackup($pdo, $original);

        $canonicalTables = static function (array $backup): array {
            $tables = $backup['tables'];
            ksort($tables, SORT_STRING);
            foreach ($tables as &$table) {
                usort($table['rows'], static fn(array $left, array $right): int => strcmp(serialize($left), serialize($right)));
            }
            unset($table);
            return $tables;
        };

        $restored = createDatabaseBackup($pdo);
        if ($canonicalTables($restored) !== $canonicalTables($original)
            || $pdo->query('PRAGMA foreign_key_check')->fetch()
            || $pdo->query('SELECT value FROM backup_unrelated')->fetchColumn() !== 'dato ajeno') {
            throw new RuntimeException('La restauración debe recuperar todas las tablas y preservar las relaciones.');
        }

        $incomplete = $original;
        unset($incomplete['tables']['clients']);
        try {
            restoreDatabaseBackup($pdo, $incomplete);
            throw new RuntimeException('No debe aceptarse un respaldo al que le falten tablas.');
        } catch (ApiException) {
        }

        $withBrokenReference = $original;
        $withBrokenReference['tables']['role_permissions']['rows'][] = ['rol inexistente', 'products'];
        try {
            restoreDatabaseBackup($pdo, $withBrokenReference);
            throw new RuntimeException('No debe restaurarse una referencia que no existe.');
        } catch (ApiException) {
        }
        $afterFailure = createDatabaseBackup($pdo);
        if ($canonicalTables($afterFailure) !== $canonicalTables($original)) {
            throw new RuntimeException('Un respaldo inválido no debe dejar cambios parciales en la base de datos.');
        }

        fwrite(STDOUT, "database-backup-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';