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
            'purchase_products' => ['product_name', 'purchase_combo_id'],
            'fiados' => ['client_nickname', 'date'],
            'fiado_products' => ['product_name', 'product_fiado_price_usd'],
            'fiado_combos' => ['combo_fiado_price_usd'],
            'fiado_combo_products' => ['fiado_combo_item_id', 'product_name', 'quantity'],
            'productions' => ['product_name', 'date'],
            'production_inputs' => ['unit_cost_usd'],
        ];
        $removedColumns = [
            'purchases' => ['supplier_id', 'purchases_supplier_rif', 'purchase_date', 'purchase_time'],
            'purchase_products' => ['product_id', 'combo_item_id'],
            'fiados' => ['client_id', 'fiado_date', 'note', 'created_at'],
            'fiado_products' => ['product_id', 'unit_price_usd', 'product_price_usd'],
            'fiado_combos' => ['product_fiado_price_usd'],
            'fiado_combo_products' => [],
            'productions' => ['product_id', 'production_date', 'cost', 'currency', 'exchange_rate', 'cost_amount', 'note', 'created_at'],
            'production_inputs' => [],
        ];
        $tableNames = array_map('strval', $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN));
        if (in_array('purchase_items', $tableNames, true) || in_array('purchase_combo_items', $tableNames, true)
            || !in_array('purchase_products', $tableNames, true) || !in_array('purchase_combos', $tableNames, true)
            || in_array('fiado_items', $tableNames, true) || !in_array('fiado_products', $tableNames, true)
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
        $legacyPdo->prepare('INSERT INTO products(code, name) VALUES (?, ?)')->execute(['MIG-001', 'Producto migración']);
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
        $legacyPdo->prepare('INSERT INTO products(code, name) VALUES (?, ?)')->execute(['MIG-COMBO-001', 'Producto combo migración']);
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

        $purchaseMigrationPdo = new PDO('sqlite::memory:');
        initializeSqliteSchema($purchaseMigrationPdo);
        $purchaseMigrationPdo->prepare('INSERT INTO suppliers(rif, name) VALUES (?, ?)')->execute(['J-PURCHASE-MIGRATION', 'Proveedor migración compra']);
        $purchaseMigrationPdo->prepare('INSERT INTO products(code, name) VALUES (?, ?)')->execute(['MIG-PURCHASE-001', 'Producto compra migración']);
        $purchaseMigrationPdo->prepare('INSERT INTO combos(name) VALUES (?)')->execute(['Combo compra migración']);
        $purchaseMigrationPdo->prepare('INSERT INTO purchases(id, supplier_rif, date, time, exchange_rate, customer_name) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute(['PURCHASE-MIGRATION-1', 'J-PURCHASE-MIGRATION', '2026-12-01', '10:00', 1, 'Bodega']);
        $purchaseMigrationPdo->prepare('INSERT INTO purchase_combos(purchase_id, combo_name, quantity, subtotal, currency) VALUES (?, ?, ?, ?, ?)')
            ->execute(['PURCHASE-MIGRATION-1', 'Combo compra migración', 2, 12, 'USD']);
        $purchaseComboId = (int)$purchaseMigrationPdo->lastInsertId();
        $purchaseMigrationPdo->exec('ALTER TABLE purchase_products RENAME COLUMN purchase_combo_id TO combo_item_id');
        $purchaseMigrationPdo->exec('DROP INDEX idx_purchase_products_purchase_combo');
        $purchaseMigrationPdo->exec('CREATE INDEX idx_purchase_products_combo_item ON purchase_products(combo_item_id)');
        $purchaseMigrationPdo->exec("ALTER TABLE purchase_products ADD COLUMN purchase_name TEXT NOT NULL DEFAULT ''");
        $purchaseProductInsert = $purchaseMigrationPdo->prepare('INSERT INTO purchase_products(purchase_id, product_name, purchase_name, quantity, subtotal, currency, combo_item_id) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $purchaseProductInsert->execute(['PURCHASE-MIGRATION-1', 'Producto compra migración', 'Componente combo', 4, 12, 'USD', $purchaseComboId]);
        $purchaseProductInsert->execute(['PURCHASE-MIGRATION-1', 'Producto compra migración', 'Producto independiente', 1, 3, 'USD', null]);
        $purchaseMigrationPdo->exec('ALTER TABLE purchase_combos RENAME TO purchase_combo_items');
        $purchaseMigrationPdo->exec('ALTER TABLE purchase_products RENAME TO purchase_items');
        initializeSqliteSchema($purchaseMigrationPdo);
        initializeSqliteSchema($purchaseMigrationPdo);
        $purchaseProductForeignKeys = $purchaseMigrationPdo->query('PRAGMA foreign_key_list(purchase_products)')->fetchAll();
        $purchaseIndexes = array_map('strval', $purchaseMigrationPdo->query("SELECT name FROM sqlite_master WHERE type = 'index'")->fetchAll(PDO::FETCH_COLUMN));
        $purchaseProductColumns = array_column($purchaseMigrationPdo->query('PRAGMA table_info(purchase_products)')->fetchAll(), 'name');
        $purchaseRows = $purchaseMigrationPdo->query('SELECT product_name, purchase_combo_id FROM purchase_products ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        if ((int)$purchaseMigrationPdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('purchase_items', 'purchase_combo_items')")->fetchColumn() !== 0
            || (int)$purchaseMigrationPdo->query('SELECT id FROM purchase_combos')->fetchColumn() !== $purchaseComboId
            || count($purchaseRows) !== 2
            || in_array('purchase_name', $purchaseProductColumns, true)
            || $purchaseRows[0]['product_name'] !== 'Producto compra migración'
            || (int)$purchaseRows[0]['purchase_combo_id'] !== $purchaseComboId
            || $purchaseRows[1]['product_name'] !== 'Producto compra migración'
            || $purchaseRows[1]['purchase_combo_id'] !== null
            || !in_array('purchase_combos', array_column($purchaseProductForeignKeys, 'table'), true)
            || in_array('idx_purchase_products_combo_item', $purchaseIndexes, true)
            || in_array('idx_purchase_items_combo_item', $purchaseIndexes, true)
            || in_array('idx_purchase_combo_items_purchase', $purchaseIndexes, true)
            || in_array('idx_purchase_combo_items_combo', $purchaseIndexes, true)
            || !in_array('idx_purchase_products_purchase_combo', $purchaseIndexes, true)
            || !in_array('idx_purchase_combos_purchase', $purchaseIndexes, true)
            || !in_array('idx_purchase_combos_combo', $purchaseIndexes, true)
            || $purchaseMigrationPdo->query('PRAGMA foreign_key_check')->fetchAll()) {
            throw new RuntimeException('La migración debe renombrar las tablas y columnas de compras conservando los datos y las relaciones de combos.');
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