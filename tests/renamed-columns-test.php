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
        $expectedColumns = [
            'purchases' => ['supplier_rif', 'date', 'time'],
            'purchase_items' => ['product_name'],
            'fiados' => ['client_nickname', 'date'],
            'fiado_products' => ['product_name', 'product_fiado_price_usd'],
            'fiado_combos' => ['combo_fiado_price_usd'],
            'fiado_combo_products' => ['fiado_combo_item_id', 'product_name', 'quantity'],
            'productions' => ['product_name', 'date'],
            'production_inputs' => ['unit_cost_usd'],
        ];
        $removedColumns = [
            'purchases' => ['supplier_id', 'purchases_supplier_rif', 'purchase_date', 'purchase_time'],
            'purchase_items' => ['product_id'],
            'fiados' => ['client_id', 'fiado_date', 'note', 'created_at'],
            'fiado_products' => ['product_id', 'unit_price_usd', 'product_price_usd'],
            'fiado_combos' => ['product_fiado_price_usd'],
            'fiado_combo_products' => [],
            'productions' => ['product_id', 'production_date', 'cost', 'currency', 'exchange_rate', 'cost_amount', 'note', 'created_at'],
            'production_inputs' => [],
        ];
        $tableNames = array_map('strval', $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN));
        if (in_array('fiado_items', $tableNames, true) || !in_array('fiado_products', $tableNames, true)
            || in_array('fiado_combo_items', $tableNames, true) || in_array('fiado_combo_item_products', $tableNames, true)
            || !in_array('fiado_combos', $tableNames, true) || !in_array('fiado_combo_products', $tableNames, true)) {
            throw new RuntimeException('El esquema debe usar los nombres actuales de las tablas de fiados.');
        }
        foreach ($expectedColumns as $table => $columns) {
            $actual = testTableColumns($pdo, $table);
            foreach ($columns as $column) {
                if (!isset($actual[$column])) {
                    throw new RuntimeException("Falta {$table}.{$column} en el esquema actual.");
                }
            }
            foreach ($removedColumns[$table] as $column) {
                if (isset($actual[$column])) {
                    throw new RuntimeException("La columna {$table}.{$column} debería haberse eliminado o renombrado.");
                }
            }
        }

        $legacyPdo = new PDO('sqlite::memory:');
        initializeSqliteSchema($legacyPdo);
        $legacyPdo->exec('ALTER TABLE fiado_products RENAME TO fiado_items');
        $legacyPdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute(['Cliente migración fiado']);
        $legacyPdo->prepare('INSERT INTO products(code, name, official_name) VALUES (?, ?, ?)')->execute(['MIG-001', 'Producto migración', 'Producto migración']);
        $legacyPdo->prepare('INSERT INTO fiados(client_nickname, date) VALUES (?, ?)')->execute(['Cliente migración fiado', '2026-12-01']);
        $fiadoId = (int)$legacyPdo->lastInsertId();
        $legacyPdo->prepare('INSERT INTO fiado_items(fiado_id, product_name, quantity, product_fiado_price_usd) VALUES (?, ?, ?, ?)')
            ->execute([$fiadoId, 'Producto migración', 2, 4.25]);
        initializeSqliteSchema($legacyPdo);
        if ((int)$legacyPdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'fiado_items'")->fetchColumn() !== 0
            || (int)$legacyPdo->query('SELECT id FROM fiado_products')->fetchColumn() !== 1
            || (float)$legacyPdo->query('SELECT product_fiado_price_usd FROM fiado_products')->fetchColumn() !== 4.25
            || $legacyPdo->query('PRAGMA foreign_key_check')->fetchAll()) {
            throw new RuntimeException('La migración debe renombrar fiado_items conservando sus filas y relaciones.');
        }

        $legacyPdo = new PDO('sqlite::memory:');
        initializeSqliteSchema($legacyPdo);
        $legacyPdo->exec('ALTER TABLE fiado_combos RENAME TO fiado_combo_items');
        $legacyPdo->exec('ALTER TABLE fiado_combo_products RENAME TO fiado_combo_item_products');
        $legacyPdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute(['Cliente migración combo']);
        $legacyPdo->prepare('INSERT INTO products(code, name, official_name) VALUES (?, ?, ?)')->execute(['MIG-COMBO-001', 'Producto combo migración', 'Producto combo migración']);
        $legacyPdo->prepare('INSERT INTO combos(name) VALUES (?)')->execute(['Combo migración']);
        $legacyPdo->prepare('INSERT INTO fiados(client_nickname, date) VALUES (?, ?)')->execute(['Cliente migración combo', '2026-12-01']);
        $fiadoId = (int)$legacyPdo->lastInsertId();
        $legacyPdo->prepare('INSERT INTO fiado_combo_items(fiado_id, combo_name, quantity, combo_fiado_price_usd) VALUES (?, ?, ?, ?)')
            ->execute([$fiadoId, 'Combo migración', 2, 4.25]);
        $fiadoComboId = (int)$legacyPdo->lastInsertId();
        $legacyPdo->prepare('INSERT INTO fiado_combo_item_products(fiado_combo_item_id, product_name, quantity) VALUES (?, ?, ?)')
            ->execute([$fiadoComboId, 'Producto combo migración', 3]);
        initializeSqliteSchema($legacyPdo);
        $comboProductForeignKeys = $legacyPdo->query('PRAGMA foreign_key_list(fiado_combo_products)')->fetchAll();
        $comboIndexes = array_map('strval', $legacyPdo->query("SELECT name FROM sqlite_master WHERE type = 'index'")->fetchAll(PDO::FETCH_COLUMN));
        if ((int)$legacyPdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('fiado_combo_items', 'fiado_combo_item_products')")->fetchColumn() !== 0
            || (int)$legacyPdo->query('SELECT id FROM fiado_combos')->fetchColumn() !== $fiadoComboId
            || (float)$legacyPdo->query('SELECT combo_fiado_price_usd FROM fiado_combos')->fetchColumn() !== 4.25
            || (float)$legacyPdo->query('SELECT quantity FROM fiado_combo_products')->fetchColumn() !== 3.0
            || !in_array('fiado_combos', array_column($comboProductForeignKeys, 'table'), true)
            || in_array('idx_fiado_combo_items_fiado', $comboIndexes, true)
            || in_array('idx_fiado_combo_items_combo', $comboIndexes, true)
            || in_array('idx_fiado_combo_item_products_product', $comboIndexes, true)
            || !in_array('idx_fiado_combos_fiado', $comboIndexes, true)
            || !in_array('idx_fiado_combos_combo', $comboIndexes, true)
            || !in_array('idx_fiado_combo_products_product', $comboIndexes, true)
            || $legacyPdo->query('PRAGMA foreign_key_check')->fetchAll()) {
            throw new RuntimeException('La migración debe renombrar las tablas de combos fiados conservando sus datos y relaciones.');
        }

        $legacyPdo = new PDO('sqlite::memory:');
        initializeSqliteSchema($legacyPdo);
        $legacyPdo->exec('ALTER TABLE fiado_combos RENAME COLUMN combo_fiado_price_usd TO product_fiado_price_usd');
        $legacyPdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute(['Cliente migración combo']);
        $legacyPdo->prepare('INSERT INTO combos(name) VALUES (?)')->execute(['Combo migración']);
        $legacyPdo->prepare('INSERT INTO fiados(client_nickname, date) VALUES (?, ?)')->execute(['Cliente migración combo', '2026-12-01']);
        $fiadoId = (int)$legacyPdo->lastInsertId();
        $legacyPdo->prepare('INSERT INTO fiado_combos(fiado_id, combo_name, quantity, product_fiado_price_usd) VALUES (?, ?, ?, ?)')
            ->execute([$fiadoId, 'Combo migración', 2, 4.25]);
        ensureComboSchema($legacyPdo);
        $migratedColumns = array_column($legacyPdo->query('PRAGMA table_info(fiado_combos)')->fetchAll(), 'name');
        if (!in_array('combo_fiado_price_usd', $migratedColumns, true)
            || in_array('product_fiado_price_usd', $migratedColumns, true)
            || (float)$legacyPdo->query('SELECT combo_fiado_price_usd FROM fiado_combos')->fetchColumn() !== 4.25) {
            throw new RuntimeException('La migración debe renombrar el precio del combo y conservar su valor.');
        }

        fwrite(STDOUT, "renamed-columns-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';