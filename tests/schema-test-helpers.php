<?php
declare(strict_types=1);

function testTableColumns(PDO $pdo, string $table): array
{
    $columns = [];
    foreach ($pdo->query("PRAGMA table_info({$table})")->fetchAll() as $column) {
        $columns[$column['name']] = $column;
    }
    return $columns;
}