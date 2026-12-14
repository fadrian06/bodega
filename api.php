<?php
declare(strict_types=1);

$cookiePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') ?: '/';
session_name('bodega_session');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => $cookiePath,
    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

final class ApiException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}

function respond(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function removeCategoryActiveColumn(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $columns = array_column($pdo->query('SHOW COLUMNS FROM categories')->fetchAll(), 'Field');
        if (in_array('is_active', $columns, true)) {
            $pdo->exec('ALTER TABLE categories DROP COLUMN is_active');
        }
        return;
    }

    $columns = array_column($pdo->query('PRAGMA table_info(categories)')->fetchAll(), 'name');
    if (in_array('is_active', $columns, true)) {
        $pdo->exec('ALTER TABLE categories DROP COLUMN is_active');
    }
}

function ensureProductCategoryColumn(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql) {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS categories (
                name VARCHAR(100) NOT NULL,
                PRIMARY KEY (name)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        removeCategoryActiveColumn($pdo);
        $columns = array_column($pdo->query('SHOW COLUMNS FROM products')->fetchAll(), 'Field');
        $hasCategory = in_array('category', $columns, true);
        if (!in_array('category_name', $columns, true)) {
            $pdo->exec('ALTER TABLE products ADD COLUMN category_name VARCHAR(100) NULL');
        }
        if ($hasCategory) {
            $pdo->exec(<<<'SQL'
                INSERT IGNORE INTO categories(name)
                SELECT DISTINCT TRIM(category)
                FROM products
                WHERE TRIM(category) <> ''
                SQL);
            $pdo->exec("UPDATE products SET category_name = NULLIF(TRIM(category), '') WHERE category_name IS NULL");
            $pdo->exec('ALTER TABLE products DROP COLUMN category');
        }
        $pdo->exec(<<<'SQL'
            INSERT IGNORE INTO categories(name)
            SELECT DISTINCT TRIM(category_name)
            FROM products
            WHERE category_name IS NOT NULL AND TRIM(category_name) <> ''
            SQL);
        $index = $pdo->query("SHOW INDEX FROM products WHERE Key_name = 'idx_products_category_name'")->fetch();
        if (!$index) {
            $pdo->exec('ALTER TABLE products ADD KEY idx_products_category_name (category_name)');
        }
        $foreignKey = $pdo->prepare(<<<'SQL'
            SELECT CONSTRAINT_NAME
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE CONSTRAINT_SCHEMA = DATABASE()
              AND TABLE_NAME = 'products'
              AND COLUMN_NAME = 'category_name'
              AND REFERENCED_TABLE_NAME = 'categories'
              AND REFERENCED_COLUMN_NAME = 'name'
            SQL);
        $foreignKey->execute();
        if (!$foreignKey->fetchColumn()) {
            $pdo->exec('ALTER TABLE products ADD CONSTRAINT fk_products_category FOREIGN KEY (category_name) REFERENCES categories(name) ON UPDATE CASCADE ON DELETE SET NULL');
        }
        return;
    }

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS categories (
            name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL
        );
        CREATE TABLE IF NOT EXISTS brands (
            name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL
        );
        SQL);
    removeCategoryActiveColumn($pdo);
    $columns = array_column($pdo->query('PRAGMA table_info(products)')->fetchAll(), 'name');
    $hasCategory = in_array('category', $columns, true);
    if (!in_array('category_name', $columns, true)) {
        $pdo->exec('ALTER TABLE products ADD COLUMN category_name TEXT NULL REFERENCES categories(name) ON UPDATE CASCADE ON DELETE SET NULL');
    }
    if ($hasCategory) {
        $pdo->exec(<<<'SQL'
            INSERT OR IGNORE INTO categories(name)
            SELECT DISTINCT TRIM(category)
            FROM products
            WHERE TRIM(category) <> '';
            SQL);
        $pdo->exec("UPDATE products SET category_name = NULLIF(TRIM(category), '') WHERE category_name IS NULL");
        $pdo->exec('ALTER TABLE products DROP COLUMN category');
    }
    $pdo->exec(<<<'SQL'
        INSERT OR IGNORE INTO categories(name)
        SELECT DISTINCT TRIM(category_name)
        FROM products
        WHERE category_name IS NOT NULL AND TRIM(category_name) <> '';
        SQL);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_products_category_name ON products(category_name)');
}

function removeUserNameColumn(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $columns = array_column($pdo->query('SHOW COLUMNS FROM users')->fetchAll(), 'Field');
        if (in_array('name', $columns, true)) {
            $pdo->exec('ALTER TABLE users DROP COLUMN name');
        }
        return;
    }

    $columns = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
    if (in_array('name', $columns, true)) {
        $pdo->exec('ALTER TABLE users DROP COLUMN name');
    }
}

function ensureUserActiveColumn(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $columns = array_column($pdo->query('SHOW COLUMNS FROM users')->fetchAll(), 'Field');
        if (!in_array('is_active', $columns, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN is_active TINYINT(1) NOT NULL DEFAULT 1');
        }
        return;
    }

    $columns = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
    if (!in_array('is_active', $columns, true)) {
        $pdo->exec('ALTER TABLE users ADD COLUMN is_active INTEGER NOT NULL DEFAULT 1');
    }
}

function migrateProductionInputCosts(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $inputColumns = $mysql
        ? array_column($pdo->query('SHOW COLUMNS FROM production_inputs')->fetchAll(), 'Field')
        : array_column($pdo->query('PRAGMA table_info(production_inputs)')->fetchAll(), 'name');
    if (!in_array('unit_cost_usd', $inputColumns, true)) {
        $pdo->exec($mysql
            ? 'ALTER TABLE production_inputs ADD COLUMN unit_cost_usd DOUBLE NOT NULL DEFAULT 0'
            : 'ALTER TABLE production_inputs ADD COLUMN unit_cost_usd REAL NOT NULL DEFAULT 0');
    }

    $productionColumns = $mysql
        ? array_column($pdo->query('SHOW COLUMNS FROM productions')->fetchAll(), 'Field')
        : array_column($pdo->query('PRAGMA table_info(productions)')->fetchAll(), 'name');
    if (in_array('cost', $productionColumns, true)) {
        $currencyColumn = in_array('currency', $productionColumns, true) ? 'pr.currency' : "'USD'";
        $rateColumn = in_array('exchange_rate', $productionColumns, true) ? 'pr.exchange_rate' : '0';
        $query = $pdo->query("SELECT pr.id, pr.cost, {$currencyColumn} AS currency, {$rateColumn} AS exchange_rate, pi.product_name, pi.quantity FROM productions pr LEFT JOIN production_inputs pi ON pi.production_id = pr.id ORDER BY pr.id");
        $productions = [];
        foreach ($query->fetchAll() as $row) {
            $productionId = (int)$row['id'];
            $productions[$productionId]['cost'] = (float)$row['cost'];
            $productions[$productionId]['currency'] = (string)$row['currency'];
            $productions[$productionId]['exchange_rate'] = (float)$row['exchange_rate'];
            if ($row['product_name'] !== null) {
                $productions[$productionId]['inputs'][] = [
                    'product_name' => (string)$row['product_name'],
                    'quantity' => (float)$row['quantity'],
                ];
            }
        }

        $updateInputCost = $pdo->prepare('UPDATE production_inputs SET unit_cost_usd = ? WHERE production_id = ? AND product_name = ?');
        foreach ($productions as $productionId => $production) {
            $inputs = $production['inputs'] ?? [];
            $currency = $production['currency'];
            $costUsd = match ($currency) {
                'USD' => $production['cost'],
                'BS' => $production['exchange_rate'] > 0
                    ? $production['cost'] / $production['exchange_rate']
                    : (abs($production['cost']) < 0.0000001
                        ? 0.0
                        : throw new RuntimeException('No se puede migrar el costo de una producción en bolívares sin una tasa válida.')),
                default => throw new RuntimeException('No se puede migrar una producción con una moneda desconocida.'),
            };
            if (count($inputs) > 1 && abs($costUsd) > 0.0000001) {
                throw new RuntimeException('No se puede migrar el costo histórico de una producción con varios insumos; se conservó el campo cost para evitar perder datos.');
            }
            if (!$inputs && abs($costUsd) > 0.0000001) {
                throw new RuntimeException('No se puede migrar el costo histórico de una producción sin insumos; se conservó el campo cost para evitar perder datos.');
            }
            foreach ($inputs as $input) {
                if ($input['quantity'] <= 0) {
                    throw new RuntimeException('No se puede migrar una producción con una cantidad de insumo inválida.');
                }
                $updateInputCost->execute([$costUsd / $input['quantity'], $productionId, $input['product_name']]);
            }
        }
    }

    foreach (['cost', 'currency', 'exchange_rate', 'milk_quantity'] as $obsoleteColumn) {
        if (!in_array($obsoleteColumn, $productionColumns, true)) {
            continue;
        }
        $pdo->exec('ALTER TABLE productions DROP COLUMN ' . $obsoleteColumn);
    }
}

function ensureProductionInputs(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS production_inputs (
                production_id BIGINT UNSIGNED NOT NULL,
                product_name VARCHAR(180) NOT NULL,
                quantity DOUBLE NOT NULL,
                unit_cost_usd DOUBLE NOT NULL DEFAULT 0,
                PRIMARY KEY (production_id, product_name),
                KEY idx_production_inputs_product (product_name),
                CONSTRAINT fk_production_inputs_production FOREIGN KEY (production_id) REFERENCES productions(id) ON DELETE CASCADE,
                CONSTRAINT fk_production_inputs_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS recipes (
                product_name VARCHAR(180) NOT NULL,
                PRIMARY KEY (product_name),
                CONSTRAINT fk_recipes_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS recipe_inputs (
                recipe_product_name VARCHAR(180) NOT NULL,
                input_product_name VARCHAR(180) NOT NULL,
                quantity DOUBLE NOT NULL,
                PRIMARY KEY (recipe_product_name, input_product_name),
                KEY idx_recipe_inputs_product (input_product_name),
                CONSTRAINT fk_recipe_inputs_recipe FOREIGN KEY (recipe_product_name) REFERENCES recipes(product_name) ON UPDATE CASCADE ON DELETE CASCADE,
                CONSTRAINT fk_recipe_inputs_product FOREIGN KEY (input_product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        $legacyColumn = $pdo->query("SHOW COLUMNS FROM productions LIKE 'milk_quantity'")->fetch();
        if ($legacyColumn) {
            $legacyInputs = $pdo->query('SELECT COALESCE(SUM(milk_quantity), 0) FROM productions')->fetchColumn();
            if ((float)$legacyInputs > 0) {
                $pdo->exec("INSERT IGNORE INTO products(code, name, fiado_price_usd, sale_price_usd) VALUES ('LEGACY-MILK', 'Leche', 0, 0)");
                $pdo->exec("INSERT IGNORE INTO production_inputs(production_id, product_name, quantity) SELECT id, 'Leche', milk_quantity FROM productions WHERE milk_quantity > 0");
            }
        }
        migrateProductionInputCosts($pdo);
        return;
    }

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS production_inputs (
            production_id INTEGER NOT NULL REFERENCES productions(id) ON DELETE CASCADE,
            product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            quantity REAL NOT NULL CHECK(quantity > 0),
            unit_cost_usd REAL NOT NULL DEFAULT 0,
            PRIMARY KEY (production_id, product_name)
        );
        CREATE INDEX IF NOT EXISTS idx_production_inputs_product ON production_inputs(product_name);
        CREATE TABLE IF NOT EXISTS recipes (
            product_name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE CASCADE
        );
        CREATE TABLE IF NOT EXISTS recipe_inputs (
            recipe_product_name TEXT NOT NULL REFERENCES recipes(product_name) ON UPDATE CASCADE ON DELETE CASCADE,
            input_product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            quantity REAL NOT NULL CHECK(quantity > 0),
            PRIMARY KEY (recipe_product_name, input_product_name)
        );
        CREATE INDEX IF NOT EXISTS idx_recipe_inputs_product ON recipe_inputs(input_product_name);
        SQL);
    $columns = array_column($pdo->query('PRAGMA table_info(productions)')->fetchAll(), 'name');
    if (in_array('milk_quantity', $columns, true)) {
        $legacyInputs = (float)$pdo->query('SELECT COALESCE(SUM(milk_quantity), 0) FROM productions')->fetchColumn();
        if ($legacyInputs > 0) {
            $pdo->exec("INSERT OR IGNORE INTO products(code, name, fiado_price_usd, sale_price_usd) VALUES ('LEGACY-MILK', 'Leche', 0, 0)");
            $pdo->exec("INSERT OR IGNORE INTO production_inputs(production_id, product_name, quantity) SELECT id, 'Leche', milk_quantity FROM productions WHERE milk_quantity > 0");
        }
    }
    migrateProductionInputCosts($pdo);
}

function ensureFiadoComboPriceColumn(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $columns = array_column($pdo->query('SHOW COLUMNS FROM fiado_combos')->fetchAll(), 'Field');
        if (!in_array('product_fiado_price_usd', $columns, true)) {
            return;
        }
        if (in_array('combo_fiado_price_usd', $columns, true)) {
            $pdo->exec('UPDATE fiado_combos SET combo_fiado_price_usd = product_fiado_price_usd');
            $pdo->exec('ALTER TABLE fiado_combos DROP COLUMN product_fiado_price_usd');
        } else {
            $pdo->exec('ALTER TABLE fiado_combos CHANGE COLUMN product_fiado_price_usd combo_fiado_price_usd DOUBLE NOT NULL');
        }
        return;
    }

    $columns = array_column($pdo->query('PRAGMA table_info(fiado_combos)')->fetchAll(), 'name');
    if (!in_array('product_fiado_price_usd', $columns, true)) {
        return;
    }
    if (in_array('combo_fiado_price_usd', $columns, true)) {
        $pdo->exec('UPDATE fiado_combos SET combo_fiado_price_usd = product_fiado_price_usd');
        $pdo->exec('ALTER TABLE fiado_combos DROP COLUMN product_fiado_price_usd');
    } else {
        $pdo->exec('ALTER TABLE fiado_combos RENAME COLUMN product_fiado_price_usd TO combo_fiado_price_usd');
    }
}

function ensureComboSchema(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $tables = [
            <<<'SQL'
                CREATE TABLE IF NOT EXISTS combos (
                    name VARCHAR(180) NOT NULL,
                    sale_price_usd DOUBLE NOT NULL DEFAULT 0,
                    fiado_price_usd DOUBLE NOT NULL DEFAULT 0,
                    available_to_customers TINYINT(1) NOT NULL DEFAULT 1,
                    PRIMARY KEY (name)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
            <<<'SQL'
                CREATE TABLE IF NOT EXISTS combo_products (
                    combo_name VARCHAR(180) NOT NULL,
                    product_name VARCHAR(180) NOT NULL,
                    quantity DOUBLE NOT NULL,
                    PRIMARY KEY (combo_name, product_name),
                    KEY idx_combo_products_product (product_name),
                    CONSTRAINT fk_combo_products_combo FOREIGN KEY (combo_name) REFERENCES combos(name) ON UPDATE CASCADE ON DELETE CASCADE,
                    CONSTRAINT fk_combo_products_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
            <<<'SQL'
                CREATE TABLE IF NOT EXISTS fiado_combos (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    fiado_id BIGINT UNSIGNED NOT NULL,
                    combo_name VARCHAR(180) NOT NULL,
                    quantity DOUBLE NOT NULL,
                    combo_fiado_price_usd DOUBLE NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_fiado_combos_fiado (fiado_id),
                    KEY idx_fiado_combos_combo (combo_name),
                    CONSTRAINT fk_fiado_combos_fiado FOREIGN KEY (fiado_id) REFERENCES fiados(id) ON DELETE CASCADE,
                    CONSTRAINT fk_fiado_combos_combo FOREIGN KEY (combo_name) REFERENCES combos(name) ON UPDATE CASCADE ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
            <<<'SQL'
                CREATE TABLE IF NOT EXISTS fiado_combo_products (
                    fiado_combo_item_id BIGINT UNSIGNED NOT NULL,
                    product_name VARCHAR(180) NOT NULL,
                    quantity DOUBLE NOT NULL,
                    PRIMARY KEY (fiado_combo_item_id, product_name),
                    KEY idx_fiado_combo_products_product (product_name),
                    CONSTRAINT fk_fiado_combo_products_item FOREIGN KEY (fiado_combo_item_id) REFERENCES fiado_combos(id) ON DELETE CASCADE,
                    CONSTRAINT fk_fiado_combo_products_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
        ];
        foreach ($tables as $table) {
            $pdo->exec($table);
        }
        $columns = array_column($pdo->query('SHOW COLUMNS FROM combos')->fetchAll(), 'Field');
        if (!in_array('available_to_customers', $columns, true)) {
            $pdo->exec('ALTER TABLE combos ADD COLUMN available_to_customers TINYINT(1) NOT NULL DEFAULT 1');
        }
        ensureFiadoComboPriceColumn($pdo);
        return;
    }

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS combos (
            name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
            sale_price_usd REAL NOT NULL DEFAULT 0 CHECK(sale_price_usd >= 0),
            fiado_price_usd REAL NOT NULL DEFAULT 0 CHECK(fiado_price_usd >= 0),
            available_to_customers INTEGER NOT NULL DEFAULT 1 CHECK(available_to_customers IN (0, 1))
        );
        CREATE TABLE IF NOT EXISTS combo_products (
            combo_name TEXT NOT NULL REFERENCES combos(name) ON UPDATE CASCADE ON DELETE CASCADE,
            product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            quantity REAL NOT NULL CHECK(quantity > 0),
            PRIMARY KEY (combo_name, product_name)
        );
        CREATE INDEX IF NOT EXISTS idx_combo_products_product ON combo_products(product_name);
        CREATE TABLE IF NOT EXISTS fiado_combos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            fiado_id INTEGER NOT NULL REFERENCES fiados(id) ON DELETE CASCADE,
            combo_name TEXT NOT NULL REFERENCES combos(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            quantity REAL NOT NULL CHECK(quantity > 0),
            combo_fiado_price_usd REAL NOT NULL CHECK(combo_fiado_price_usd >= 0)
        );
        CREATE INDEX IF NOT EXISTS idx_fiado_combos_fiado ON fiado_combos(fiado_id);
        CREATE INDEX IF NOT EXISTS idx_fiado_combos_combo ON fiado_combos(combo_name);
        CREATE TABLE IF NOT EXISTS fiado_combo_products (
            fiado_combo_item_id INTEGER NOT NULL REFERENCES fiado_combos(id) ON DELETE CASCADE,
            product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            quantity REAL NOT NULL CHECK(quantity > 0),
            PRIMARY KEY (fiado_combo_item_id, product_name)
        );
        CREATE INDEX IF NOT EXISTS idx_fiado_combo_products_product ON fiado_combo_products(product_name);
        SQL);
    $columns = array_column($pdo->query('PRAGMA table_info(combos)')->fetchAll(), 'name');
    if (!in_array('available_to_customers', $columns, true)) {
        $pdo->exec('ALTER TABLE combos ADD COLUMN available_to_customers INTEGER NOT NULL DEFAULT 1 CHECK(available_to_customers IN (0, 1))');
    }
    ensureFiadoComboPriceColumn($pdo);
}

function ensurePurchaseComboSchema(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $columns = array_column($pdo->query('SHOW COLUMNS FROM purchase_products')->fetchAll(), 'Field');
        if (in_array('purchase_name', $columns, true)) {
            $pdo->exec('ALTER TABLE purchase_products DROP COLUMN purchase_name');
        }
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS purchase_combos (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                purchase_id VARCHAR(60) NOT NULL,
                combo_name VARCHAR(180) NOT NULL,
                quantity DOUBLE NOT NULL,
                subtotal DOUBLE NOT NULL,
                currency VARCHAR(3) NOT NULL,
                PRIMARY KEY (id),
                KEY idx_purchase_combos_purchase (purchase_id),
                KEY idx_purchase_combos_combo (combo_name),
                CONSTRAINT fk_purchase_combos_purchase FOREIGN KEY (purchase_id) REFERENCES purchases(id) ON UPDATE CASCADE ON DELETE CASCADE,
                CONSTRAINT fk_purchase_combos_combo FOREIGN KEY (combo_name) REFERENCES combos(name) ON UPDATE CASCADE ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL);
        $columns = array_column($pdo->query('SHOW COLUMNS FROM purchase_products')->fetchAll(), 'Field');
        $hasLegacyColumn = in_array('combo_item_id', $columns, true);
        $hasCurrentColumn = in_array('purchase_combo_id', $columns, true);
        if ($hasLegacyColumn && $hasCurrentColumn) {
            throw new RuntimeException('Existen las columnas combo_item_id y purchase_combo_id; no se puede migrar sin arriesgar datos.');
        }
        if ($hasLegacyColumn) {
            $foreignKeys = $pdo->prepare(<<<'SQL'
                SELECT DISTINCT CONSTRAINT_NAME
                FROM information_schema.KEY_COLUMN_USAGE
                WHERE CONSTRAINT_SCHEMA = DATABASE()
                  AND TABLE_NAME = 'purchase_products'
                  AND COLUMN_NAME = 'combo_item_id'
                  AND REFERENCED_TABLE_NAME IS NOT NULL
                SQL);
            $foreignKeys->execute();
            foreach ($foreignKeys->fetchAll(PDO::FETCH_COLUMN) as $constraintName) {
                $constraintName = str_replace('`', '``', (string)$constraintName);
                $pdo->exec("ALTER TABLE purchase_products DROP FOREIGN KEY `{$constraintName}`");
            }
            foreach (['idx_purchase_products_combo_item', 'idx_purchase_items_combo_item'] as $indexName) {
                if ($pdo->query("SHOW INDEX FROM purchase_products WHERE Key_name = '{$indexName}'")->fetch()) {
                    $pdo->exec("ALTER TABLE purchase_products DROP INDEX {$indexName}");
                }
            }
            $pdo->exec('ALTER TABLE purchase_products CHANGE COLUMN combo_item_id purchase_combo_id BIGINT UNSIGNED NULL');
        } elseif (!$hasCurrentColumn) {
            $pdo->exec('ALTER TABLE purchase_products ADD COLUMN purchase_combo_id BIGINT UNSIGNED NULL');
        }
        $index = $pdo->query("SHOW INDEX FROM purchase_products WHERE Column_name = 'purchase_combo_id'")->fetch();
        if (!$index) {
            $pdo->exec('ALTER TABLE purchase_products ADD KEY idx_purchase_products_purchase_combo (purchase_combo_id)');
        }
        $foreignKey = $pdo->prepare(<<<'SQL'
            SELECT CONSTRAINT_NAME
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE CONSTRAINT_SCHEMA = DATABASE()
              AND TABLE_NAME = 'purchase_products'
              AND COLUMN_NAME = 'purchase_combo_id'
              AND REFERENCED_TABLE_NAME = 'purchase_combos'
              AND REFERENCED_COLUMN_NAME = 'id'
            LIMIT 1
            SQL);
        $foreignKey->execute();
        if (!$foreignKey->fetchColumn()) {
            $pdo->exec('ALTER TABLE purchase_products ADD CONSTRAINT fk_purchase_products_purchase_combo FOREIGN KEY (purchase_combo_id) REFERENCES purchase_combos(id) ON DELETE CASCADE');
        }
        return;
    }

    $columns = array_column($pdo->query('PRAGMA table_info(purchase_products)')->fetchAll(), 'name');
    if (in_array('purchase_name', $columns, true)) {
        $pdo->exec('ALTER TABLE purchase_products DROP COLUMN purchase_name');
    }
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS purchase_combos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            purchase_id TEXT NOT NULL REFERENCES purchases(id) ON UPDATE CASCADE ON DELETE CASCADE,
            combo_name TEXT NOT NULL REFERENCES combos(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            quantity REAL NOT NULL CHECK(quantity > 0),
            subtotal REAL NOT NULL CHECK(subtotal >= 0),
            currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS'))
        );
        CREATE INDEX IF NOT EXISTS idx_purchase_combos_purchase ON purchase_combos(purchase_id);
        CREATE INDEX IF NOT EXISTS idx_purchase_combos_combo ON purchase_combos(combo_name);
        SQL);
    $columns = array_column($pdo->query('PRAGMA table_info(purchase_products)')->fetchAll(), 'name');
    $hasLegacyColumn = in_array('combo_item_id', $columns, true);
    $hasCurrentColumn = in_array('purchase_combo_id', $columns, true);
    if ($hasLegacyColumn && $hasCurrentColumn) {
        throw new RuntimeException('Existen las columnas combo_item_id y purchase_combo_id; no se puede migrar sin arriesgar datos.');
    }
    if ($hasLegacyColumn) {
        $pdo->exec('ALTER TABLE purchase_products RENAME COLUMN combo_item_id TO purchase_combo_id');
    } elseif (!$hasCurrentColumn) {
        $pdo->exec('ALTER TABLE purchase_products ADD COLUMN purchase_combo_id INTEGER NULL REFERENCES purchase_combos(id) ON DELETE CASCADE');
    }
    $pdo->exec('DROP INDEX IF EXISTS idx_purchase_products_combo_item');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_purchase_products_purchase_combo ON purchase_products(purchase_combo_id)');
}

function ensureSalesSchema(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $tables = [
            <<<'SQL'
                CREATE TABLE IF NOT EXISTS sales (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    date DATE NOT NULL,
                    client_nickname VARCHAR(80) NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_sales_date (date),
                    KEY idx_sales_client (client_nickname),
                    CONSTRAINT fk_sales_client FOREIGN KEY (client_nickname) REFERENCES clients(nickname) ON UPDATE CASCADE ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
            <<<'SQL'
                CREATE TABLE IF NOT EXISTS sale_payments (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    sale_id BIGINT UNSIGNED NOT NULL,
                    amount DOUBLE NOT NULL,
                    currency VARCHAR(3) NOT NULL,
                    exchange_rate DOUBLE NOT NULL,
                    paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    KEY idx_sale_payments_sale (sale_id),
                    CONSTRAINT fk_sale_payments_sale FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
            <<<'SQL'
                CREATE TABLE IF NOT EXISTS sale_products (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    sale_id BIGINT UNSIGNED NOT NULL,
                    product_name VARCHAR(180) NOT NULL,
                    quantity DOUBLE NOT NULL,
                    unit_price_usd DOUBLE NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_sale_products_sale (sale_id),
                    KEY idx_sale_products_product (product_name),
                    CONSTRAINT fk_sale_products_sale FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE,
                    CONSTRAINT fk_sale_products_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
            <<<'SQL'
                CREATE TABLE IF NOT EXISTS sale_combos (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    sale_id BIGINT UNSIGNED NOT NULL,
                    combo_name VARCHAR(180) NOT NULL,
                    quantity DOUBLE NOT NULL,
                    unit_price_usd DOUBLE NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_sale_combos_sale (sale_id),
                    KEY idx_sale_combos_combo (combo_name),
                    CONSTRAINT fk_sale_combos_sale FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE,
                    CONSTRAINT fk_sale_combos_combo FOREIGN KEY (combo_name) REFERENCES combos(name) ON UPDATE CASCADE ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
            <<<'SQL'
                CREATE TABLE IF NOT EXISTS sale_combo_products (
                    sale_combo_id BIGINT UNSIGNED NOT NULL,
                    product_name VARCHAR(180) NOT NULL,
                    quantity DOUBLE NOT NULL,
                    PRIMARY KEY (sale_combo_id, product_name),
                    KEY idx_sale_combo_products_product (product_name),
                    CONSTRAINT fk_sale_combo_products_combo FOREIGN KEY (sale_combo_id) REFERENCES sale_combos(id) ON DELETE CASCADE,
                    CONSTRAINT fk_sale_combo_products_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
        ];
        foreach ($tables as $table) {
            $pdo->exec($table);
        }
        $clientColumn = $pdo->query("SHOW COLUMNS FROM sales LIKE 'client_nickname'")->fetch();
        if (!$clientColumn) {
            $pdo->exec('ALTER TABLE sales ADD COLUMN client_nickname VARCHAR(80) NULL AFTER date');
        }
        $pdo->exec("INSERT IGNORE INTO clients(nickname) SELECT 'Cliente histórico' WHERE EXISTS (SELECT 1 FROM sales WHERE client_nickname IS NULL OR client_nickname = '')");
        $pdo->exec("UPDATE sales SET client_nickname = 'Cliente histórico' WHERE client_nickname IS NULL OR client_nickname = ''");
        $clientIndex = $pdo->query("SHOW INDEX FROM sales WHERE Key_name = 'idx_sales_client'")->fetch();
        if (!$clientIndex) {
            $pdo->exec('ALTER TABLE sales ADD KEY idx_sales_client (client_nickname)');
        }
        $clientForeignKey = $pdo->prepare(<<<'SQL'
            SELECT CONSTRAINT_NAME
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE CONSTRAINT_SCHEMA = DATABASE()
              AND TABLE_NAME = 'sales'
              AND COLUMN_NAME = 'client_nickname'
              AND REFERENCED_TABLE_NAME = 'clients'
            LIMIT 1
            SQL);
        $clientForeignKey->execute();
        if (!$clientForeignKey->fetchColumn()) {
            $pdo->exec('ALTER TABLE sales ADD CONSTRAINT fk_sales_client FOREIGN KEY (client_nickname) REFERENCES clients(nickname) ON UPDATE CASCADE ON DELETE RESTRICT');
        }
        migrateLegacySaleItems($pdo);
        ensureLegacySalesPayments($pdo);
        return;
    }

    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS sales (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            date TEXT NOT NULL,
            client_nickname TEXT NOT NULL REFERENCES clients(nickname) ON UPDATE CASCADE ON DELETE RESTRICT
        );
        CREATE INDEX IF NOT EXISTS idx_sales_date ON sales(date);
        CREATE TABLE IF NOT EXISTS sale_payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            sale_id INTEGER NOT NULL REFERENCES sales(id) ON DELETE CASCADE,
            amount REAL NOT NULL CHECK(amount > 0),
            currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS')),
            exchange_rate REAL NOT NULL CHECK(exchange_rate > 0),
            paid_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE INDEX IF NOT EXISTS idx_sale_payments_sale ON sale_payments(sale_id);
        CREATE TABLE IF NOT EXISTS sale_products (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            sale_id INTEGER NOT NULL REFERENCES sales(id) ON DELETE CASCADE,
            product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            quantity REAL NOT NULL CHECK(quantity > 0),
            unit_price_usd REAL NOT NULL CHECK(unit_price_usd >= 0)
        );
        CREATE INDEX IF NOT EXISTS idx_sale_products_sale ON sale_products(sale_id);
        CREATE INDEX IF NOT EXISTS idx_sale_products_product ON sale_products(product_name);
        CREATE TABLE IF NOT EXISTS sale_combos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            sale_id INTEGER NOT NULL REFERENCES sales(id) ON DELETE CASCADE,
            combo_name TEXT NOT NULL REFERENCES combos(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            quantity REAL NOT NULL CHECK(quantity > 0),
            unit_price_usd REAL NOT NULL CHECK(unit_price_usd >= 0)
        );
        CREATE INDEX IF NOT EXISTS idx_sale_combos_sale ON sale_combos(sale_id);
        CREATE INDEX IF NOT EXISTS idx_sale_combos_combo ON sale_combos(combo_name);
        CREATE TABLE IF NOT EXISTS sale_combo_products (
            sale_combo_id INTEGER NOT NULL REFERENCES sale_combos(id) ON DELETE CASCADE,
            product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            quantity REAL NOT NULL CHECK(quantity > 0),
            PRIMARY KEY (sale_combo_id, product_name)
        );
        CREATE INDEX IF NOT EXISTS idx_sale_combo_products_product ON sale_combo_products(product_name);
        SQL);
    $saleColumns = array_column($pdo->query('PRAGMA table_info(sales)')->fetchAll(), 'name');
    if (!in_array('client_nickname', $saleColumns, true)) {
        $pdo->exec('ALTER TABLE sales ADD COLUMN client_nickname TEXT NULL REFERENCES clients(nickname) ON UPDATE CASCADE ON DELETE RESTRICT');
    }
    $pdo->exec("INSERT OR IGNORE INTO clients(nickname) SELECT 'Cliente histórico' WHERE EXISTS (SELECT 1 FROM sales WHERE client_nickname IS NULL OR client_nickname = '')");
    $pdo->exec("UPDATE sales SET client_nickname = 'Cliente histórico' WHERE client_nickname IS NULL OR client_nickname = ''");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_sales_client ON sales(client_nickname)');
    migrateLegacySaleItems($pdo);
    ensureLegacySalesPayments($pdo);
}

function migrateLegacySaleItems(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql) {
        $tableExists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $tableExists->execute(['sale_items']);
        $hasLegacyItems = (int)$tableExists->fetchColumn() > 0;
        $tableExists->closeCursor();
        $tableExists->execute(['sale_combo_item_products']);
        $hasLegacyComponents = (int)$tableExists->fetchColumn() > 0;
        $tableExists->closeCursor();
    } else {
        $tableExists = $pdo->prepare("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?");
        $tableExists->execute(['sale_items']);
        $hasLegacyItems = (int)$tableExists->fetchColumn() > 0;
        $tableExists->closeCursor();
        $tableExists->execute(['sale_combo_item_products']);
        $hasLegacyComponents = (int)$tableExists->fetchColumn() > 0;
        $tableExists->closeCursor();
    }
    if (!$hasLegacyItems) {
        if ($hasLegacyComponents) {
            throw new RuntimeException('Existe sale_combo_item_products sin sale_items; no se puede migrar sin arriesgar datos.');
        }
        return;
    }

    $invalidItems = (int)$pdo->query("SELECT COUNT(*) FROM sale_items WHERE item_type IS NULL OR item_type NOT IN ('product', 'combo')")->fetchColumn();
    if ($invalidItems > 0) {
        throw new RuntimeException('Hay artículos de venta históricos con un tipo desconocido; se conservaron las tablas antiguas.');
    }

    if ($hasLegacyComponents) {
        $invalidComponents = (int)$pdo->query(<<<'SQL'
            SELECT COUNT(*)
            FROM sale_combo_item_products snapshot
            LEFT JOIN sale_items item ON item.id = snapshot.sale_item_id
            WHERE item.id IS NULL OR item.item_type <> 'combo'
            SQL)->fetchColumn();
        if ($invalidComponents > 0) {
            throw new RuntimeException('Hay componentes históricos de combos enlazados a artículos que no son combos; corrige esas relaciones antes de migrar las ventas.');
        }
    }

    $pdo->exec(<<<'SQL'
        INSERT INTO sale_products(id, sale_id, product_name, quantity, unit_price_usd)
        SELECT legacy.id, legacy.sale_id, legacy.product_name, legacy.quantity, legacy.unit_price_usd
        FROM sale_items legacy
        WHERE legacy.item_type = 'product'
          AND NOT EXISTS (SELECT 1 FROM sale_products current WHERE current.id = legacy.id)
        SQL);
    $pdo->exec(<<<'SQL'
        INSERT INTO sale_combos(id, sale_id, combo_name, quantity, unit_price_usd)
        SELECT legacy.id, legacy.sale_id, legacy.combo_name, legacy.quantity, legacy.unit_price_usd
        FROM sale_items legacy
        WHERE legacy.item_type = 'combo'
          AND NOT EXISTS (SELECT 1 FROM sale_combos current WHERE current.id = legacy.id)
        SQL);

    $invalidProducts = (int)$pdo->query(<<<'SQL'
        SELECT COUNT(*)
        FROM sale_items legacy
        LEFT JOIN sale_products current ON current.id = legacy.id
        WHERE legacy.item_type = 'product'
          AND (current.id IS NULL OR current.sale_id <> legacy.sale_id OR current.product_name <> legacy.product_name
               OR current.quantity <> legacy.quantity OR current.unit_price_usd <> legacy.unit_price_usd)
        SQL)->fetchColumn();
    $invalidCombos = (int)$pdo->query(<<<'SQL'
        SELECT COUNT(*)
        FROM sale_items legacy
        LEFT JOIN sale_combos current ON current.id = legacy.id
        WHERE legacy.item_type = 'combo'
          AND (current.id IS NULL OR current.sale_id <> legacy.sale_id OR current.combo_name <> legacy.combo_name
               OR current.quantity <> legacy.quantity OR current.unit_price_usd <> legacy.unit_price_usd)
        SQL)->fetchColumn();
    if ($invalidProducts > 0 || $invalidCombos > 0) {
        throw new RuntimeException('No se pudieron verificar los artículos migrados de ventas; se conservaron las tablas antiguas.');
    }

    if ($hasLegacyComponents) {
        $pdo->exec(<<<'SQL'
            INSERT INTO sale_combo_products(sale_combo_id, product_name, quantity)
            SELECT snapshot.sale_item_id, snapshot.product_name, snapshot.quantity
            FROM sale_combo_item_products snapshot
            WHERE NOT EXISTS (
                SELECT 1 FROM sale_combo_products current
                WHERE current.sale_combo_id = snapshot.sale_item_id AND current.product_name = snapshot.product_name
            )
            SQL);
        $invalidSnapshots = (int)$pdo->query(<<<'SQL'
            SELECT COUNT(*)
            FROM sale_combo_item_products legacy
            LEFT JOIN sale_combo_products current
              ON current.sale_combo_id = legacy.sale_item_id AND current.product_name = legacy.product_name
            WHERE current.sale_combo_id IS NULL OR current.quantity <> legacy.quantity
            SQL)->fetchColumn();
        if ($invalidSnapshots > 0) {
            throw new RuntimeException('No se pudieron verificar las instantáneas de combos vendidos; se conservaron las tablas antiguas.');
        }
        $pdo->exec('DROP TABLE sale_combo_item_products');
    }
    $pdo->exec('DROP TABLE sale_items');
}

function ensureLegacySalesPayments(PDO $pdo): void
{
    $pdo->exec(<<<'SQL'
        INSERT INTO sale_payments(sale_id, amount, currency, exchange_rate)
        SELECT totals.sale_id, totals.total_usd, 'USD', 1
        FROM (
            SELECT sale_lines.sale_id, SUM(sale_lines.subtotal_usd) AS total_usd
            FROM (
                SELECT sale_id, quantity * unit_price_usd AS subtotal_usd FROM sale_products
                UNION ALL
                SELECT sale_id, quantity * unit_price_usd AS subtotal_usd FROM sale_combos
            ) sale_lines
            GROUP BY sale_lines.sale_id
        ) totals
        WHERE totals.total_usd > 0
          AND NOT EXISTS (SELECT 1 FROM sale_payments p WHERE p.sale_id = totals.sale_id)
        SQL);
}

function databaseTableExists(PDO $pdo, string $table): bool
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?');
        $stmt->execute([$table]);
        return $stmt->fetchColumn() !== false;
    }

    $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
    $stmt->execute([$table]);
    return $stmt->fetchColumn() !== false;
}

function databaseTableColumns(PDO $pdo, string $table): array
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        return array_map('strval', array_column($pdo->query("SHOW COLUMNS FROM {$table}")->fetchAll(), 'Field'));
    }

    return array_map('strval', array_column($pdo->query("PRAGMA table_info({$table})")->fetchAll(), 'name'));
}

function ensureWithdrawalSchema(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $tables = [
            <<<'SQL'
                CREATE TABLE IF NOT EXISTS withdrawals (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    date DATE NOT NULL,
                    reason VARCHAR(16) NOT NULL,
                    user_email VARCHAR(180) NULL,
                    PRIMARY KEY (id),
                    KEY idx_withdrawals_date (date),
                    KEY idx_withdrawals_user_email (user_email),
                    CONSTRAINT fk_withdrawals_user FOREIGN KEY (user_email) REFERENCES users(email) ON UPDATE CASCADE ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
            <<<'SQL'
                CREATE TABLE IF NOT EXISTS withdrawal_combos (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    withdrawal_id BIGINT UNSIGNED NOT NULL,
                    combo_name VARCHAR(180) NOT NULL,
                    quantity DOUBLE NOT NULL,
                    sale_price_usd DOUBLE NULL,
                    PRIMARY KEY (id),
                    KEY idx_withdrawal_combos_withdrawal (withdrawal_id),
                    KEY idx_withdrawal_combos_combo (combo_name),
                    CONSTRAINT fk_withdrawal_combos_withdrawal FOREIGN KEY (withdrawal_id) REFERENCES withdrawals(id) ON DELETE CASCADE,
                    CONSTRAINT fk_withdrawal_combos_combo FOREIGN KEY (combo_name) REFERENCES combos(name) ON UPDATE CASCADE ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
            <<<'SQL'
                CREATE TABLE IF NOT EXISTS withdrawal_combo_products (
                    withdrawal_combo_id BIGINT UNSIGNED NOT NULL,
                    product_name VARCHAR(180) NOT NULL,
                    quantity DOUBLE NOT NULL,
                    PRIMARY KEY (withdrawal_combo_id, product_name),
                    KEY idx_withdrawal_combo_products_product (product_name),
                    CONSTRAINT fk_withdrawal_combo_products_combo FOREIGN KEY (withdrawal_combo_id) REFERENCES withdrawal_combos(id) ON DELETE CASCADE,
                    CONSTRAINT fk_withdrawal_combo_products_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
            <<<'SQL'
                CREATE TABLE IF NOT EXISTS withdrawal_products (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    withdrawal_id BIGINT UNSIGNED NOT NULL,
                    product_name VARCHAR(180) NOT NULL,
                    quantity DOUBLE NOT NULL,
                    sale_price_usd DOUBLE NULL,
                    PRIMARY KEY (id),
                    KEY idx_withdrawal_products_withdrawal (withdrawal_id),
                    KEY idx_withdrawal_products_product (product_name),
                    CONSTRAINT fk_withdrawal_products_withdrawal FOREIGN KEY (withdrawal_id) REFERENCES withdrawals(id) ON DELETE CASCADE,
                    CONSTRAINT fk_withdrawal_products_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL,
        ];
        foreach ($tables as $table) {
            $pdo->exec($table);
        }
    } else {
        $pdo->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS withdrawals (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                date TEXT NOT NULL,
                reason TEXT NOT NULL CHECK(reason IN ('personal', 'gift', 'lost', 'damaged')),
                user_email TEXT REFERENCES users(email) ON UPDATE CASCADE ON DELETE RESTRICT
            );
            CREATE INDEX IF NOT EXISTS idx_withdrawals_date ON withdrawals(date);
            CREATE INDEX IF NOT EXISTS idx_withdrawals_user_email ON withdrawals(user_email);
            CREATE TABLE IF NOT EXISTS withdrawal_combos (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                withdrawal_id INTEGER NOT NULL REFERENCES withdrawals(id) ON DELETE CASCADE,
                combo_name TEXT NOT NULL REFERENCES combos(name) ON UPDATE CASCADE ON DELETE RESTRICT,
                quantity REAL NOT NULL CHECK(quantity > 0),
                sale_price_usd REAL NULL
            );
            CREATE INDEX IF NOT EXISTS idx_withdrawal_combos_withdrawal ON withdrawal_combos(withdrawal_id);
            CREATE INDEX IF NOT EXISTS idx_withdrawal_combos_combo ON withdrawal_combos(combo_name);
            CREATE TABLE IF NOT EXISTS withdrawal_combo_products (
                withdrawal_combo_id INTEGER NOT NULL REFERENCES withdrawal_combos(id) ON DELETE CASCADE,
                product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
                quantity REAL NOT NULL CHECK(quantity > 0),
                PRIMARY KEY (withdrawal_combo_id, product_name)
            );
            CREATE INDEX IF NOT EXISTS idx_withdrawal_combo_products_product ON withdrawal_combo_products(product_name);
            CREATE TABLE IF NOT EXISTS withdrawal_products (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                withdrawal_id INTEGER NOT NULL REFERENCES withdrawals(id) ON DELETE CASCADE,
                product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
                quantity REAL NOT NULL CHECK(quantity > 0),
                sale_price_usd REAL NULL
            );
            CREATE INDEX IF NOT EXISTS idx_withdrawal_products_withdrawal ON withdrawal_products(withdrawal_id);
            CREATE INDEX IF NOT EXISTS idx_withdrawal_products_product ON withdrawal_products(product_name);
            SQL);
    }

    migrateLegacyWithdrawals($pdo);
}

function migrateLegacyWithdrawals(PDO $pdo): void
{
    $hasProducts = databaseTableExists($pdo, 'stock_withdrawals');
    $hasCombos = databaseTableExists($pdo, 'stock_combo_withdrawals');
    $hasComboProducts = databaseTableExists($pdo, 'stock_combo_withdrawal_products');
    if (!$hasProducts && !$hasCombos) {
        if ($hasComboProducts) {
            throw new RuntimeException('Existe stock_combo_withdrawal_products sin stock_combo_withdrawals; no se puede migrar sin arriesgar datos.');
        }
        return;
    }
    if ($hasComboProducts && !$hasCombos) {
        throw new RuntimeException('Existe stock_combo_withdrawal_products sin stock_combo_withdrawals; no se puede migrar sin arriesgar datos.');
    }

    $productColumns = $hasProducts ? databaseTableColumns($pdo, 'stock_withdrawals') : [];
    $comboColumns = $hasCombos ? databaseTableColumns($pdo, 'stock_combo_withdrawals') : [];
    $componentColumns = $hasComboProducts ? databaseTableColumns($pdo, 'stock_combo_withdrawal_products') : [];
    foreach ([
        'stock_withdrawals' => [$hasProducts, $productColumns, ['id', 'product_name', 'date', 'quantity', 'reason']],
        'stock_combo_withdrawals' => [$hasCombos, $comboColumns, ['id', 'combo_name', 'date', 'quantity', 'reason']],
        'stock_combo_withdrawal_products' => [$hasComboProducts, $componentColumns, ['withdrawal_id', 'product_name', 'quantity']],
    ] as [$exists, $columns, $required]) {
        if ($exists && array_diff($required, $columns)) {
            throw new RuntimeException('Una tabla histórica de retiros no tiene las columnas esperadas; se conservaron los datos originales.');
        }
    }

    if ($hasComboProducts) {
        $invalidComponents = (int)$pdo->query(<<<'SQL'
            SELECT COUNT(*)
            FROM stock_combo_withdrawal_products snapshot
            LEFT JOIN stock_combo_withdrawals legacy ON legacy.id = snapshot.withdrawal_id
            WHERE legacy.id IS NULL OR legacy.quantity <= 0 OR snapshot.quantity <= 0
            SQL)->fetchColumn();
        if ($invalidComponents > 0) {
            throw new RuntimeException('Hay componentes históricos de retiros de combos sin una línea válida; se conservaron las tablas antiguas.');
        }
    }

    $productSalePrice = in_array('sale_price_usd', $productColumns, true) ? 'legacy.sale_price_usd' : 'NULL';
    $productUserEmail = in_array('user_email', $productColumns, true) ? 'legacy.user_email' : 'NULL';
    $comboSalePrice = in_array('sale_price_usd', $comboColumns, true) ? 'legacy.sale_price_usd' : 'NULL';
    $comboUserEmail = in_array('user_email', $comboColumns, true) ? 'legacy.user_email' : 'NULL';
    $productIdOffset = $hasProducts ? (int)$pdo->query('SELECT COALESCE(MAX(id), 0) FROM stock_withdrawals')->fetchColumn() : 0;
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }

    try {
        if ($hasProducts) {
            $pdo->exec(<<<SQL
                INSERT INTO withdrawals(id, date, reason, user_email)
                SELECT legacy.id, legacy.date, legacy.reason, {$productUserEmail}
                FROM stock_withdrawals legacy
                WHERE NOT EXISTS (SELECT 1 FROM withdrawals migrated WHERE migrated.id = legacy.id)
                SQL);
            $pdo->exec(<<<SQL
                INSERT INTO withdrawal_products(id, withdrawal_id, product_name, quantity, sale_price_usd)
                SELECT legacy.id, legacy.id, legacy.product_name, legacy.quantity, {$productSalePrice}
                FROM stock_withdrawals legacy
                WHERE NOT EXISTS (SELECT 1 FROM withdrawal_products migrated WHERE migrated.id = legacy.id)
                SQL);
            $invalidProducts = (int)$pdo->query(<<<SQL
                SELECT COUNT(*)
                FROM stock_withdrawals legacy
                LEFT JOIN withdrawals header ON header.id = legacy.id
                LEFT JOIN withdrawal_products item ON item.id = legacy.id
                WHERE header.id IS NULL OR item.id IS NULL OR item.withdrawal_id <> legacy.id
                   OR item.product_name <> legacy.product_name OR item.quantity <> legacy.quantity
                   OR COALESCE(item.sale_price_usd, -1) <> COALESCE({$productSalePrice}, -1)
                   OR header.date <> legacy.date OR header.reason <> legacy.reason
                   OR NOT ((header.user_email = {$productUserEmail}) OR (header.user_email IS NULL AND {$productUserEmail} IS NULL))
                SQL)->fetchColumn();
            if ($invalidProducts > 0) {
                throw new RuntimeException('No se pudieron verificar los retiros históricos de productos; se conservaron las tablas antiguas.');
            }
        }

        if ($hasCombos) {
            $insertHeaders = $pdo->prepare(<<<SQL
                INSERT INTO withdrawals(id, date, reason, user_email)
                SELECT ? + legacy.id, legacy.date, legacy.reason, {$comboUserEmail}
                FROM stock_combo_withdrawals legacy
                WHERE NOT EXISTS (SELECT 1 FROM withdrawals migrated WHERE migrated.id = ? + legacy.id)
                SQL);
            $insertHeaders->execute([$productIdOffset, $productIdOffset]);
            $insertHeaders->closeCursor();

            $insertCombos = $pdo->prepare(<<<SQL
                INSERT INTO withdrawal_combos(id, withdrawal_id, combo_name, quantity, sale_price_usd)
                SELECT legacy.id, ? + legacy.id, legacy.combo_name, legacy.quantity, {$comboSalePrice}
                FROM stock_combo_withdrawals legacy
                WHERE NOT EXISTS (SELECT 1 FROM withdrawal_combos migrated WHERE migrated.id = legacy.id)
                SQL);
            $insertCombos->execute([$productIdOffset]);
            $insertCombos->closeCursor();

            $invalidCombos = (int)$pdo->query(<<<SQL
                SELECT COUNT(*)
                FROM stock_combo_withdrawals legacy
                LEFT JOIN withdrawals header ON header.id = {$productIdOffset} + legacy.id
                LEFT JOIN withdrawal_combos item ON item.id = legacy.id
                WHERE header.id IS NULL OR item.id IS NULL OR item.withdrawal_id <> {$productIdOffset} + legacy.id
                   OR item.combo_name <> legacy.combo_name OR item.quantity <> legacy.quantity
                   OR COALESCE(item.sale_price_usd, -1) <> COALESCE({$comboSalePrice}, -1)
                   OR header.date <> legacy.date OR header.reason <> legacy.reason
                   OR NOT ((header.user_email = {$comboUserEmail}) OR (header.user_email IS NULL AND {$comboUserEmail} IS NULL))
                SQL)->fetchColumn();
            if ($invalidCombos > 0) {
                throw new RuntimeException('No se pudieron verificar los retiros históricos de combos; se conservaron las tablas antiguas.');
            }
        }

        if ($hasComboProducts) {
            $pdo->exec(<<<'SQL'
                INSERT INTO withdrawal_combo_products(withdrawal_combo_id, product_name, quantity)
                SELECT snapshot.withdrawal_id, snapshot.product_name, snapshot.quantity / legacy.quantity
                FROM stock_combo_withdrawal_products snapshot
                JOIN stock_combo_withdrawals legacy ON legacy.id = snapshot.withdrawal_id
                WHERE NOT EXISTS (
                    SELECT 1 FROM withdrawal_combo_products migrated
                    WHERE migrated.withdrawal_combo_id = snapshot.withdrawal_id
                      AND migrated.product_name = snapshot.product_name
                )
                SQL);
            $invalidSnapshots = (int)$pdo->query(<<<'SQL'
                SELECT COUNT(*)
                FROM stock_combo_withdrawal_products legacy
                JOIN stock_combo_withdrawals old_combo ON old_combo.id = legacy.withdrawal_id
                LEFT JOIN withdrawal_combo_products migrated
                  ON migrated.withdrawal_combo_id = legacy.withdrawal_id AND migrated.product_name = legacy.product_name
                WHERE migrated.withdrawal_combo_id IS NULL
                   OR ABS(migrated.quantity * old_combo.quantity - legacy.quantity) > 0.000001
                SQL)->fetchColumn();
            if ($invalidSnapshots > 0) {
                throw new RuntimeException('No se pudieron verificar las instantáneas de combos retirados; se conservaron las tablas antiguas.');
            }
        }

        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $error) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }

    if ($hasComboProducts) {
        $pdo->exec('DROP TABLE stock_combo_withdrawal_products');
    }
    if ($hasCombos) {
        $pdo->exec('DROP TABLE stock_combo_withdrawals');
    }
    if ($hasProducts) {
        $pdo->exec('DROP TABLE stock_withdrawals');
    }
}

function ensureProductPricingColumns(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $columns = array_column($pdo->query('SHOW COLUMNS FROM products')->fetchAll(), 'Field');
        $hasLegacyPrice = in_array('price_usd', $columns, true);
        $hasFiadoPrice = in_array('fiado_price_usd', $columns, true);
        $copyLegacySalePrice = $hasLegacyPrice;
        if ($hasLegacyPrice && !$hasFiadoPrice) {
            $pdo->exec('ALTER TABLE products CHANGE COLUMN price_usd fiado_price_usd DOUBLE NOT NULL DEFAULT 0');
            $hasFiadoPrice = true;
            $hasLegacyPrice = false;
            $copyLegacySalePrice = true;
        }
        if (!$hasFiadoPrice) {
            $pdo->exec('ALTER TABLE products ADD COLUMN fiado_price_usd DOUBLE NOT NULL DEFAULT 0');
        }
        if (!in_array('sale_price_usd', $columns, true)) {
            $pdo->exec('ALTER TABLE products ADD COLUMN sale_price_usd DOUBLE NOT NULL DEFAULT 0');
        }
        if (!in_array('unit', $columns, true)) {
            $pdo->exec("ALTER TABLE products ADD COLUMN unit VARCHAR(8) NOT NULL DEFAULT 'unit'");
        }
        if (!in_array('allow_decimals', $columns, true)) {
            $pdo->exec('ALTER TABLE products ADD COLUMN allow_decimals TINYINT(1) NOT NULL DEFAULT 1');
        }
        if ($copyLegacySalePrice) {
            $sourceColumn = $hasLegacyPrice ? 'price_usd' : 'fiado_price_usd';
            $pdo->exec("UPDATE products SET sale_price_usd = {$sourceColumn}");
        }
        if ($hasLegacyPrice) {
            $pdo->exec('ALTER TABLE products DROP COLUMN price_usd');
        }

        $columns = array_column($pdo->query('SHOW COLUMNS FROM fiado_products')->fetchAll(), 'Field');
        if (in_array('product_price_usd', $columns, true)) {
            if (in_array('product_fiado_price_usd', $columns, true)) {
                $pdo->exec('UPDATE fiado_products SET product_fiado_price_usd = product_price_usd');
                $pdo->exec('ALTER TABLE fiado_products DROP COLUMN product_price_usd');
            } else {
                $pdo->exec('ALTER TABLE fiado_products CHANGE COLUMN product_price_usd product_fiado_price_usd DOUBLE NOT NULL');
            }
        }
        return;
    }

    $columns = array_column($pdo->query('PRAGMA table_info(products)')->fetchAll(), 'name');
    $hasLegacyPrice = in_array('price_usd', $columns, true);
    $hasFiadoPrice = in_array('fiado_price_usd', $columns, true);
    $copyLegacySalePrice = $hasLegacyPrice;
    if ($hasLegacyPrice && !$hasFiadoPrice) {
        $pdo->exec('ALTER TABLE products RENAME COLUMN price_usd TO fiado_price_usd');
        $hasFiadoPrice = true;
        $hasLegacyPrice = false;
        $copyLegacySalePrice = true;
    }
    if (!$hasFiadoPrice) {
        $pdo->exec('ALTER TABLE products ADD COLUMN fiado_price_usd REAL NOT NULL DEFAULT 0');
    }
    if (!in_array('sale_price_usd', $columns, true)) {
        $pdo->exec('ALTER TABLE products ADD COLUMN sale_price_usd REAL NOT NULL DEFAULT 0');
    }
    if (!in_array('unit', $columns, true)) {
        $pdo->exec("ALTER TABLE products ADD COLUMN unit TEXT NOT NULL DEFAULT 'unit' CHECK(unit IN ('unit', 'kg', 'l'))");
    }
    if (!in_array('allow_decimals', $columns, true)) {
        $pdo->exec('ALTER TABLE products ADD COLUMN allow_decimals INTEGER NOT NULL DEFAULT 1 CHECK(allow_decimals IN (0, 1))');
    }
    if ($copyLegacySalePrice) {
        $sourceColumn = $hasLegacyPrice ? 'price_usd' : 'fiado_price_usd';
        $pdo->exec("UPDATE products SET sale_price_usd = {$sourceColumn}");
    }
    if ($hasLegacyPrice) {
        $pdo->exec('ALTER TABLE products DROP COLUMN price_usd');
    }

    $columns = array_column($pdo->query('PRAGMA table_info(fiado_products)')->fetchAll(), 'name');
    if (in_array('product_price_usd', $columns, true)) {
        if (in_array('product_fiado_price_usd', $columns, true)) {
            $pdo->exec('UPDATE fiado_products SET product_fiado_price_usd = product_price_usd');
            $pdo->exec('ALTER TABLE fiado_products DROP COLUMN product_price_usd');
        } else {
            $pdo->exec('ALTER TABLE fiado_products RENAME COLUMN product_price_usd TO product_fiado_price_usd');
        }
    }
}

function ensureProductMetadataColumns(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $columns = array_column($pdo->query('SHOW COLUMNS FROM products')->fetchAll(), 'Field');
        if (!in_array('presentation', $columns, true)) {
            $pdo->exec("ALTER TABLE products ADD COLUMN presentation VARCHAR(80) NOT NULL DEFAULT ''");
        }
        if (!in_array('aliases', $columns, true)) {
            $pdo->exec('ALTER TABLE products ADD COLUMN aliases TEXT NULL');
        }
        migrateProductPurchaseNamesToAliases($pdo);
        return;
    }

    $columns = array_column($pdo->query('PRAGMA table_info(products)')->fetchAll(), 'name');
    if (!in_array('presentation', $columns, true)) {
        $pdo->exec("ALTER TABLE products ADD COLUMN presentation TEXT NOT NULL DEFAULT ''");
    }
    if (!in_array('aliases', $columns, true)) {
        $pdo->exec("ALTER TABLE products ADD COLUMN aliases TEXT NOT NULL DEFAULT '[]'");
    }
    migrateProductPurchaseNamesToAliases($pdo);
}

function migrateProductPurchaseNamesToAliases(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $columns = $mysql
        ? array_column($pdo->query('SHOW COLUMNS FROM products')->fetchAll(), 'Field')
        : array_column($pdo->query('PRAGMA table_info(products)')->fetchAll(), 'name');
    if (!in_array('purchase_name', $columns, true)) {
        return;
    }

    $products = $pdo->query('SELECT name, purchase_name, aliases FROM products')->fetchAll();
    $update = $pdo->prepare('UPDATE products SET aliases = ? WHERE name = ?');
    foreach ($products as $product) {
        $purchaseName = trim((string)$product['purchase_name']);
        $productName = (string)$product['name'];
        $aliases = productAliasesFromStorage($product['aliases'] ?? null);
        if ($purchaseName !== '') {
            array_unshift($aliases, $purchaseName);
        }
        $aliases = productAliasesFromInput($aliases, $productName);
        $update->execute([json_encode($aliases, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $product['name']]);
    }
    $pdo->exec('ALTER TABLE products DROP COLUMN purchase_name');
}

function migrateOfficialNamesToAliases(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $columns = $mysql
        ? array_column($pdo->query('SHOW COLUMNS FROM products')->fetchAll(), 'Field')
        : array_column($pdo->query('PRAGMA table_info(products)')->fetchAll(), 'name');
    if (!in_array('official_name', $columns, true)) {
        return;
    }

    $products = $pdo->query('SELECT name, official_name, aliases FROM products')->fetchAll();
    $update = $pdo->prepare('UPDATE products SET aliases = ? WHERE name = ?');
    foreach ($products as $product) {
        $officialName = trim((string)$product['official_name']);
        if ($officialName === '' || mb_strtolower($officialName, 'UTF-8') === mb_strtolower((string)$product['name'], 'UTF-8')) {
            continue;
        }
        $aliases = productAliasesFromStorage($product['aliases'] ?? null);
        $seenAliases = array_fill_keys(array_map(static fn(string $alias): string => mb_strtolower($alias, 'UTF-8'), $aliases), true);
        if (!isset($seenAliases[mb_strtolower($officialName, 'UTF-8')])) {
            $aliases[] = $officialName;
        }
        $update->execute([json_encode($aliases, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $product['name']]);
    }
    $pdo->exec('ALTER TABLE products DROP COLUMN official_name');
}

function ensureProductIdentityColumns(PDO $pdo): void
{
    migrateOfficialNamesToAliases($pdo);
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $columns = array_column($pdo->query('SHOW COLUMNS FROM products')->fetchAll(), 'Field');
        if (!in_array('code', $columns, true)) {
            $pdo->exec('ALTER TABLE products ADD COLUMN code VARCHAR(80) NULL');
        }
        $codeRows = $pdo->query("SELECT name FROM products WHERE code IS NULL OR code = '' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        $updateCode = $pdo->prepare('UPDATE products SET code = ? WHERE name = ?');
        foreach ($codeRows as $index => $productKey) {
            $updateCode->execute([sprintf('LEGACY-%06d', $index + 1), $productKey]);
        }
        $primary = $pdo->query("SHOW INDEX FROM products WHERE Key_name = 'PRIMARY'")->fetch();
        if (($primary['Column_name'] ?? '') !== 'code') {
            $productKeyIndex = $pdo->query("SHOW INDEX FROM products WHERE Key_name = 'uq_products_product_key'")->fetch();
            if (!$productKeyIndex) {
                $pdo->exec('ALTER TABLE products ADD UNIQUE KEY uq_products_product_key (name)');
            }
            $pdo->exec('ALTER TABLE products DROP PRIMARY KEY, MODIFY code VARCHAR(80) NOT NULL, ADD PRIMARY KEY (code)');
        }
        return;
    }

    $columns = array_column($pdo->query('PRAGMA table_info(products)')->fetchAll(), 'name');
    if (in_array('code', $columns, true)) {
        return;
    }

    $products = $pdo->query('SELECT * FROM products ORDER BY name')->fetchAll();
    $pdo->exec('PRAGMA foreign_keys = OFF');
    try {
        $pdo->beginTransaction();
        $pdo->exec(<<<'SQL'
            CREATE TABLE products_new (
                code TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
                name TEXT NOT NULL COLLATE NOCASE UNIQUE,
                fiado_price_usd REAL NOT NULL DEFAULT 0,
                sale_price_usd REAL NOT NULL DEFAULT 0,
                category_name TEXT REFERENCES categories(name) ON UPDATE CASCADE ON DELETE SET NULL,
                brand_name TEXT REFERENCES brands(name) ON UPDATE CASCADE ON DELETE SET NULL,
                presentation TEXT NOT NULL DEFAULT '',
                aliases TEXT NOT NULL DEFAULT '[]',
                unit TEXT NOT NULL DEFAULT 'unit' CHECK(unit IN ('unit', 'kg', 'l')),
                allow_decimals INTEGER NOT NULL DEFAULT 1 CHECK(allow_decimals IN (0, 1))
            )
            SQL);
        $insert = $pdo->prepare('INSERT INTO products_new(code, name, fiado_price_usd, sale_price_usd, category_name, brand_name, presentation, aliases, unit, allow_decimals) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($products as $index => $product) {
            $insert->execute([
                sprintf('LEGACY-%06d', $index + 1),
                $product['name'],
                $product['fiado_price_usd'],
                $product['sale_price_usd'],
                $product['category_name'] ?? null,
                $product['brand_name'] ?? $product['brand'] ?? null,
                $product['presentation'] ?? '',
                $product['aliases'] ?? '[]',
                $product['unit'] ?? 'unit',
                $product['allow_decimals'] ?? 1,
            ]);
        }
        $pdo->exec('DROP TABLE products');
        $pdo->exec('ALTER TABLE products_new RENAME TO products');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_products_category_name ON products(category_name)');
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    } finally {
        $pdo->exec('PRAGMA foreign_keys = ON');
    }
    if ($pdo->query('PRAGMA foreign_key_check')->fetch()) {
        throw new RuntimeException('La migración de códigos dejó referencias de productos inválidas.');
    }
}

function productAliasesFromStorage(mixed $value): array
{
    if (!is_string($value) || trim($value) === '') {
        return [];
    }
    $aliases = json_decode($value, true);
    if (!is_array($aliases)) {
        return [];
    }
    return array_values(array_filter($aliases, static fn(mixed $alias): bool => is_string($alias) && trim($alias) !== ''));
}

function productAliasesFromInput(mixed $value, string $productName): array
{
    if (is_array($value)) {
        $rawAliases = $value;
    } elseif (is_string($value)) {
        $rawAliases = preg_split('/[,;\r\n]+/', $value) ?: [];
    } else {
        $rawAliases = [];
    }
    if (count($rawAliases) > 23) {
        throw new ApiException('Un producto puede tener como máximo 23 alias.');
    }

    $aliases = [];
    $seen = [mb_strtolower(trim($productName), 'UTF-8') => true];
    foreach ($rawAliases as $rawAlias) {
        if (!is_string($rawAlias)) {
            throw new ApiException('Cada alias del producto debe ser texto.');
        }
        $alias = trim($rawAlias);
        if ($alias === '') {
            continue;
        }
        if (mb_strlen($alias, 'UTF-8') > 180) {
            throw new ApiException('Cada alias puede tener como máximo 180 caracteres.');
        }
        $key = mb_strtolower($alias, 'UTF-8');
        if (!isset($seen[$key])) {
            $aliases[] = $alias;
            $seen[$key] = true;
        }
    }
    return $aliases;
}

function validateProductAliases(PDO $pdo, string $productName, string $originalName, array $aliases, string $code): array
{
    $knownNames = [];
    $knownAliases = [];
    $knownCodes = [];
    $existingAliases = [];
    if ($originalName !== '') {
        $existingProduct = $pdo->prepare('SELECT aliases FROM products WHERE name = ?');
        $existingProduct->execute([$originalName]);
        $existingAliases = array_fill_keys(array_map(
            static fn(string $alias): string => mb_strtolower($alias, 'UTF-8'),
            productAliasesFromStorage($existingProduct->fetchColumn() ?: null)
        ), true);
    }
    $products = $pdo->query('SELECT name, code, aliases FROM products')->fetchAll();
    foreach ($products as $product) {
        if (mb_strtolower((string)$product['name'], 'UTF-8') === mb_strtolower($originalName, 'UTF-8')) {
            continue;
        }
        $knownNames[mb_strtolower((string)$product['name'], 'UTF-8')] = (string)$product['name'];
        $knownCodes[mb_strtolower((string)$product['code'], 'UTF-8')] = (string)$product['code'];
        foreach (productAliasesFromStorage($product['aliases'] ?? null) as $alias) {
            $knownAliases[mb_strtolower($alias, 'UTF-8')] = (string)$product['name'];
        }
    }

    $officialNameKey = mb_strtolower($productName, 'UTF-8');
    if (isset($knownAliases[$officialNameKey])) {
        throw new ApiException('El nombre ya está registrado como alias de ' . $knownAliases[$officialNameKey] . '.');
    }
    $codeKey = mb_strtolower($code, 'UTF-8');
    if (isset($knownCodes[$codeKey])) {
        throw new ApiException('Ya existe un producto con ese código.');
    }
    foreach ($aliases as $alias) {
        $aliasKey = mb_strtolower($alias, 'UTF-8');
        if (isset($knownNames[$aliasKey]) && !isset($existingAliases[$aliasKey])) {
            throw new ApiException('El alias ' . $alias . ' ya es el nombre de otro producto.');
        }
        if (isset($knownAliases[$aliasKey]) && !isset($existingAliases[$aliasKey])) {
            throw new ApiException('El alias ' . $alias . ' ya está asignado a ' . $knownAliases[$aliasKey] . '.');
        }
    }
    return $aliases;
}

function productNameByAlias(PDO $pdo, string $nameOrAlias): ?string
{
    $product = $pdo->prepare('SELECT name FROM products WHERE code = ?');
    $product->execute([$nameOrAlias]);
    $productKey = $product->fetchColumn();
    if ($productKey !== false) {
        return (string)$productKey;
    }

    $product = $pdo->prepare('SELECT name FROM products WHERE name = ?');
    $product->execute([$nameOrAlias]);
    $productKey = $product->fetchColumn();
    if ($productKey !== false) {
        return (string)$productKey;
    }

    $matches = [];
    $lookup = mb_strtolower(trim($nameOrAlias), 'UTF-8');
    foreach ($pdo->query('SELECT name, brand_name, presentation, aliases FROM products')->fetchAll() as $row) {
        $brandName = trim((string)($row['brand_name'] ?? ''));
        $presentation = trim((string)$row['presentation']);
        $displayName = ($brandName !== '' ? $brandName . ' → ' : '') . (string)$row['name'] . ($presentation !== '' ? ' → ' . $presentation : '');
        $recognizedNames = [
            (string)$row['name'],
            $displayName,
            ...productAliasesFromStorage($row['aliases'] ?? null),
        ];
        foreach ($recognizedNames as $recognizedName) {
            if ($recognizedName !== '' && mb_strtolower(trim($recognizedName), 'UTF-8') === $lookup) {
                $matches[] = (string)$row['name'];
                break;
            }
        }
    }
    if (count($matches) > 1) {
        throw new ApiException('Ese alias coincide con más de un producto. Corrige los alias antes de continuar.');
    }
    return $matches[0] ?? null;
}

function generatedProductCode(PDO $pdo, string $productName, array $reservedCodes = []): string
{
    $base = mb_strtoupper(trim((string)preg_replace('/[^\p{L}\p{N}]+/u', '-', $productName), '-'), 'UTF-8');
    $base = mb_substr($base !== '' ? $base : 'PRODUCTO', 0, 80, 'UTF-8');
    $reserved = array_fill_keys(array_map(static fn(string $code): string => mb_strtolower($code, 'UTF-8'), $reservedCodes), true);
    $exists = $pdo->prepare('SELECT 1 FROM products WHERE code = ?');
    for ($suffix = 1; ; $suffix++) {
        $suffixText = $suffix === 1 ? '' : '-' . $suffix;
        $candidate = mb_substr($base, 0, 80 - mb_strlen($suffixText, 'UTF-8'), 'UTF-8') . $suffixText;
        $key = mb_strtolower($candidate, 'UTF-8');
        if (isset($reserved[$key])) {
            continue;
        }
        $exists->execute([$candidate]);
        if ($exists->fetchColumn() === false) {
            return $candidate;
        }
    }
}

function productStorageKey(PDO $pdo, string $officialName, string $code): string
{
    $lookup = $pdo->prepare('SELECT 1 FROM products WHERE name = ?');
    $lookup->execute([$officialName]);
    if ($lookup->fetchColumn() === false) {
        return $officialName;
    }
    $key = 'SKU:' . $code;
    $lookup->execute([$key]);
    if ($lookup->fetchColumn() !== false) {
        throw new ApiException('Ese código ya está asociado a otro producto.');
    }
    return $key;
}

function ensureBrandSchema(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql) {
        $pdo->exec('CREATE TABLE IF NOT EXISTS brands (name VARCHAR(100) NOT NULL PRIMARY KEY) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
        $columns = array_fill_keys(array_map('strval', array_column($pdo->query('SHOW COLUMNS FROM products')->fetchAll(), 'Field')), true);
    } else {
        $pdo->exec('CREATE TABLE IF NOT EXISTS brands (name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL)');
        $columns = array_fill_keys(array_map('strval', array_column($pdo->query('PRAGMA table_info(products)')->fetchAll(), 'name')), true);
    }

    foreach (['brand', 'brand_name'] as $column) {
        if (!isset($columns[$column])) {
            continue;
        }
        $insertMode = $mysql ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
        $pdo->exec("{$insertMode} INTO brands(name) SELECT DISTINCT TRIM({$column}) FROM products WHERE TRIM({$column}) <> ''");
    }
    ensureProductBrandNameColumn($pdo);
}

function ensureProductBrandNameColumn(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql) {
        $columns = array_fill_keys(array_map('strval', array_column($pdo->query('SHOW COLUMNS FROM products')->fetchAll(), 'Field')), true);
        if (!isset($columns['brand_name'])) {
            $pdo->exec('ALTER TABLE products ADD COLUMN brand_name VARCHAR(100) NULL');
        }
        if (isset($columns['brand'])) {
            if (isset($columns['brand_name'])) {
                $conflicts = (int)$pdo->query("SELECT COUNT(*) FROM products WHERE TRIM(brand) <> '' AND brand_name IS NOT NULL AND TRIM(brand_name) <> '' AND LOWER(TRIM(brand)) <> LOWER(TRIM(brand_name))")->fetchColumn();
                if ($conflicts > 0) {
                    throw new RuntimeException('products contiene brand y brand_name con valores distintos; no se puede migrar sin arriesgar datos.');
                }
                $pdo->exec("UPDATE products SET brand_name = COALESCE(NULLIF(TRIM(brand_name), ''), NULLIF(TRIM(brand), ''))");
            } else {
                $pdo->exec("UPDATE products SET brand_name = NULLIF(TRIM(brand), '')");
            }
            $pdo->exec('ALTER TABLE products DROP COLUMN brand');
        }
        $index = $pdo->query("SHOW INDEX FROM products WHERE Key_name = 'idx_products_brand_name'")->fetch();
        if (!$index) {
            $pdo->exec('ALTER TABLE products ADD KEY idx_products_brand_name (brand_name)');
        }
        $foreignKey = $pdo->prepare(<<<'SQL'
            SELECT column_usage.CONSTRAINT_NAME, referential_constraint.DELETE_RULE
            FROM information_schema.KEY_COLUMN_USAGE column_usage
            JOIN information_schema.REFERENTIAL_CONSTRAINTS referential_constraint
              ON referential_constraint.CONSTRAINT_SCHEMA = column_usage.CONSTRAINT_SCHEMA
             AND referential_constraint.TABLE_NAME = column_usage.TABLE_NAME
             AND referential_constraint.CONSTRAINT_NAME = column_usage.CONSTRAINT_NAME
            WHERE column_usage.CONSTRAINT_SCHEMA = DATABASE()
              AND column_usage.TABLE_NAME = 'products'
              AND column_usage.COLUMN_NAME = 'brand_name'
              AND column_usage.REFERENCED_TABLE_NAME = 'brands'
              AND column_usage.REFERENCED_COLUMN_NAME = 'name'
            SQL);
        $foreignKey->execute();
        $brandForeignKey = $foreignKey->fetch();
        if ($brandForeignKey && strtoupper((string)$brandForeignKey['DELETE_RULE']) !== 'SET NULL') {
            $constraintName = str_replace('`', '``', (string)$brandForeignKey['CONSTRAINT_NAME']);
            $pdo->exec("ALTER TABLE products DROP FOREIGN KEY `{$constraintName}`");
            $brandForeignKey = false;
        }
        if (!$brandForeignKey) {
            $pdo->exec('ALTER TABLE products ADD CONSTRAINT fk_products_brand FOREIGN KEY (brand_name) REFERENCES brands(name) ON UPDATE CASCADE ON DELETE SET NULL');
        }
        return;
    }

    $columns = array_fill_keys(array_map('strval', array_column($pdo->query('PRAGMA table_info(products)')->fetchAll(), 'name')), true);
    if (!isset($columns['brand_name'])) {
        $pdo->exec('ALTER TABLE products ADD COLUMN brand_name TEXT NULL REFERENCES brands(name) ON UPDATE CASCADE ON DELETE SET NULL');
    }
    if (isset($columns['brand'])) {
        if (isset($columns['brand_name'])) {
            $conflicts = (int)$pdo->query("SELECT COUNT(*) FROM products WHERE TRIM(brand) <> '' AND brand_name IS NOT NULL AND TRIM(brand_name) <> '' AND LOWER(TRIM(brand)) <> LOWER(TRIM(brand_name))")->fetchColumn();
            if ($conflicts > 0) {
                throw new RuntimeException('products contiene brand y brand_name con valores distintos; no se puede migrar sin arriesgar datos.');
            }
            $pdo->exec("UPDATE products SET brand_name = COALESCE(NULLIF(TRIM(brand_name), ''), NULLIF(TRIM(brand), ''))");
        } else {
            $pdo->exec("UPDATE products SET brand_name = NULLIF(TRIM(brand), '')");
        }
        $pdo->exec('ALTER TABLE products DROP COLUMN brand');
    }
    ensureSqliteProductBrandForeignKey($pdo);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_products_brand_name ON products(brand_name)');
}

function ensureSqliteProductBrandForeignKey(PDO $pdo): void
{
    $foreignKeys = $pdo->query('PRAGMA foreign_key_list(products)')->fetchAll();
    $brandForeignKey = array_values(array_filter(
        $foreignKeys,
        static fn(array $key): bool => $key['table'] === 'brands' && $key['from'] === 'brand_name' && $key['to'] === 'name'
    ))[0] ?? null;
    if ($brandForeignKey && strtoupper((string)$brandForeignKey['on_delete']) === 'SET NULL') {
        return;
    }

    $columns = array_column($pdo->query('PRAGMA table_info(products)')->fetchAll(), 'name');
    if (!in_array('code', $columns, true)) {
        ensureProductIdentityColumns($pdo);
    }

    $pdo->exec('PRAGMA foreign_keys = OFF');
    try {
        $pdo->beginTransaction();
        $pdo->exec(<<<'SQL'
            CREATE TABLE products_brand_name_new (
                code TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
                name TEXT UNIQUE COLLATE NOCASE NOT NULL,
                fiado_price_usd REAL NOT NULL DEFAULT 0,
                sale_price_usd REAL NOT NULL DEFAULT 0,
                category_name TEXT REFERENCES categories(name) ON UPDATE CASCADE ON DELETE SET NULL,
                brand_name TEXT REFERENCES brands(name) ON UPDATE CASCADE ON DELETE SET NULL,
                presentation TEXT NOT NULL DEFAULT '',
                aliases TEXT NOT NULL DEFAULT '[]',
                unit TEXT NOT NULL DEFAULT 'unit' CHECK(unit IN ('unit', 'kg', 'l')),
                allow_decimals INTEGER NOT NULL DEFAULT 1 CHECK(allow_decimals IN (0, 1))
            );
            INSERT INTO products_brand_name_new(code, name, fiado_price_usd, sale_price_usd, category_name, brand_name, presentation, aliases, unit, allow_decimals)
            SELECT code, name, fiado_price_usd, sale_price_usd, category_name, brand_name, presentation, aliases, unit, allow_decimals FROM products;
            DROP TABLE products;
            ALTER TABLE products_brand_name_new RENAME TO products;
            CREATE INDEX IF NOT EXISTS idx_products_category_name ON products(category_name);
            CREATE INDEX IF NOT EXISTS idx_products_brand_name ON products(brand_name);
            SQL);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    } finally {
        $pdo->exec('PRAGMA foreign_keys = ON');
    }

    if ($pdo->query('PRAGMA foreign_key_check')->fetch()) {
        throw new RuntimeException('La migración de marca dejó referencias de productos inválidas.');
    }
}

function ensureProductInitialStockColumn(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $columns = array_column($pdo->query('SHOW COLUMNS FROM products')->fetchAll(), 'Field');
        if (!in_array('initial_stock', $columns, true)) {
            $pdo->exec('ALTER TABLE products ADD COLUMN initial_stock DOUBLE NOT NULL DEFAULT 0');
        }
        $legacyTable = $pdo->prepare(<<<'SQL'
            SELECT COUNT(*)
            FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'product_opening_stocks'
            SQL);
        $legacyTable->execute();
        if ((int)$legacyTable->fetchColumn() > 0) {
            $pdo->exec(<<<'SQL'
                UPDATE products product
                JOIN product_opening_stocks opening ON opening.product_name = product.name
                SET product.initial_stock = opening.quantity
                SQL);
            $pdo->exec('DROP TABLE product_opening_stocks');
        }
        return;
    }

    $columns = array_column($pdo->query('PRAGMA table_info(products)')->fetchAll(), 'name');
    $legacyTableExists = $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'product_opening_stocks'")->fetchColumn() !== false;
    $ownsTransaction = !$pdo->inTransaction();
    try {
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        if (!in_array('initial_stock', $columns, true)) {
            $pdo->exec('ALTER TABLE products ADD COLUMN initial_stock REAL NOT NULL DEFAULT 0 CHECK(initial_stock >= 0)');
        }
        if ($legacyTableExists) {
            $pdo->exec(<<<'SQL'
                UPDATE products
                SET initial_stock = (
                    SELECT opening.quantity
                    FROM product_opening_stocks opening
                    WHERE opening.product_name = products.name
                )
                WHERE EXISTS (
                    SELECT 1
                    FROM product_opening_stocks opening
                    WHERE opening.product_name = products.name
                )
                SQL);
            $pdo->exec('DROP TABLE product_opening_stocks');
        }
        if ($ownsTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $error) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function localConfig(?string $configPath = null): array
{
    $configPath ??= __DIR__ . '/storage/config.local.php';
    if (!is_file($configPath)) {
        return [];
    }

    $config = require $configPath;
    return is_array($config) ? $config : [];
}

function rolePermissionCatalog(): array
{
    return [
        'dashboard' => 'Resumen',
        'purchases' => 'Compras',
        'sales' => 'Ventas',
        'fiados' => 'Fiados',
        'products' => 'Productos',
        'brands' => 'Marcas',
        'combos' => 'Combos',
        'categories' => 'Categorías',
        'withdrawals' => 'Retiros',
        'productions' => 'Producciones',
        'recipes' => 'Recetas',
        'suppliers' => 'Proveedores',
        'clients' => 'Clientes',
        'users' => 'Usuarios',
        'roles' => 'Roles',
        'settings' => 'Configuración de la bodega',
    ];
}

function ensureRoleSchema(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql) {
        $columns = array_column($pdo->query('SHOW COLUMNS FROM users')->fetchAll(), 'Field');
        if (!in_array('role_name', $columns, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN role_name VARCHAR(80) NULL');
        }
        $index = $pdo->query("SHOW INDEX FROM users WHERE Key_name = 'idx_users_role_name'")->fetch();
        if (!$index) {
            $pdo->exec('ALTER TABLE users ADD KEY idx_users_role_name (role_name)');
        }
        $foreignKey = $pdo->prepare(<<<'SQL'
            SELECT CONSTRAINT_NAME
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE CONSTRAINT_SCHEMA = DATABASE()
              AND TABLE_NAME = 'users'
              AND COLUMN_NAME = 'role_name'
              AND REFERENCED_TABLE_NAME = 'roles'
              AND REFERENCED_COLUMN_NAME = 'name'
            SQL);
        $foreignKey->execute();
        if (!$foreignKey->fetchColumn()) {
            $pdo->exec('ALTER TABLE users ADD CONSTRAINT fk_users_role FOREIGN KEY (role_name) REFERENCES roles(name) ON UPDATE CASCADE ON DELETE RESTRICT');
        }
        $pdo->exec("INSERT IGNORE INTO roles(name, is_system) VALUES ('Administrador', 1)");
        $pdo->exec("UPDATE roles SET is_system = 1 WHERE name = 'Administrador'");
        $insertPermission = $pdo->prepare('INSERT IGNORE INTO role_permissions(role_name, permission) VALUES (?, ?)');
    } else {
        $columns = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
        if (!in_array('role_name', $columns, true)) {
            $pdo->exec('ALTER TABLE users ADD COLUMN role_name TEXT NULL REFERENCES roles(name) ON UPDATE CASCADE ON DELETE RESTRICT');
        }
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_users_role_name ON users(role_name)');
        $pdo->exec("INSERT OR IGNORE INTO roles(name, is_system) VALUES ('Administrador', 1)");
        $pdo->exec("UPDATE roles SET is_system = 1 WHERE name = 'Administrador'");
        $insertPermission = $pdo->prepare('INSERT OR IGNORE INTO role_permissions(role_name, permission) VALUES (?, ?)');
    }

    foreach (array_keys(rolePermissionCatalog()) as $permission) {
        $insertPermission->execute(['Administrador', $permission]);
    }
    $pdo->exec("UPDATE users SET role_name = 'Administrador' WHERE role_name IS NULL OR role_name = ''");
}

function getRolePermissions(PDO $pdo, string $roleName): array
{
    $stmt = $pdo->prepare('SELECT permission FROM role_permissions WHERE role_name = ? ORDER BY permission');
    $stmt->execute([$roleName]);
    return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function userPermissions(PDO $pdo, string $email): array
{
    $stmt = $pdo->prepare('SELECT role_name FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $roleName = $stmt->fetchColumn();
    return $roleName === false || $roleName === null ? [] : getRolePermissions($pdo, (string)$roleName);
}

function userHasPermission(PDO $pdo, string $email, string $permission): bool
{
    return in_array($permission, userPermissions($pdo, $email), true);
}

function requirePermission(PDO $pdo, string $permission): void
{
    requireAuth();
    if (!userHasPermission($pdo, (string)$_SESSION['user_email'], $permission)) {
        throw new ApiException('Tu rol no tiene permiso para realizar esta acción.', 403);
    }
}

function filterDashboardData(array $data, array $permissions): array
{
    $dependencies = [
        'purchases' => ['products', 'suppliers'],
        'fiados' => ['clients', 'products', 'combos'],
        'products' => ['categories', 'brands'],
        'combos' => ['products'],
        'withdrawals' => ['products', 'combos'],
        'sales' => ['products', 'combos'],
        'productions' => ['products'],
        'recipes' => ['products'],
    ];
    $visible = array_fill_keys($permissions, true);
    foreach ($permissions as $permission) {
        foreach ($dependencies[$permission] ?? [] as $dependency) {
            $visible[$dependency] = true;
        }
    }
    $keys = [
        'purchases' => 'purchases', 'sales' => 'sales', 'fiados' => 'fiados', 'products' => 'products',
        'combos' => 'combos', 'categories' => 'categories', 'brands' => 'brands', 'withdrawals' => 'withdrawals',
        'productions' => 'productions', 'recipes' => 'productionRecipes', 'suppliers' => 'suppliers',
        'clients' => 'clients', 'users' => 'users',
    ];
    foreach ($keys as $permission => $key) {
        if (!isset($visible[$permission])) {
            $data[$key] = [];
        }
    }
    if (!isset($visible['roles']) && !isset($visible['users'])) {
        $data['roles'] = [];
    } elseif (!isset($visible['roles'])) {
        $data['roles'] = array_values(array_map(
            static fn(array $role): array => ['id' => $role['id'], 'name' => $role['name']],
            array_filter($data['roles'], static fn(array $role): bool => array_diff($role['permissions'], $permissions) === [])
        ));
    }
    if (!isset($visible['dashboard'])) {
        unset($data['dashboard']);
    } elseif (isset($data['dashboard'])) {
        $movementPermissions = [
            'purchase' => 'purchases', 'sale' => 'sales', 'fiado' => 'fiados',
            'production' => 'productions', 'withdrawal' => 'withdrawals',
        ];
        $data['dashboard']['latest'] = array_values(array_filter(
            $data['dashboard']['latest'],
            static fn(array $item): bool => in_array($movementPermissions[$item['type']] ?? '', $permissions, true)
        ));
        if (!isset($visible['sales'])) {
            $data['dashboard']['sales_total_usd'] = 0;
            $data['dashboard']['sales_count'] = 0;
        }
    }
    return $data;
}

function permissionForEntity(string $entity): string
{
    $permission = [
        'brand' => 'settings', 'exchange_rate' => 'settings', 'purchase' => 'purchases', 'fiado' => 'fiados',
        'product' => 'products', 'product_brand' => 'brands', 'combo' => 'combos', 'category' => 'categories',
        'withdrawal' => 'withdrawals', 'sale' => 'sales', 'production' => 'productions', 'recipe' => 'recipes',
        'supplier' => 'suppliers', 'client' => 'clients', 'user' => 'users', 'role' => 'roles',
    ][$entity] ?? null;
    if ($permission === null) {
        throw new ApiException('El tipo de registro solicitado no es válido.', 404);
    }
    return $permission;
}

function ensureDelegatedPermissions(PDO $pdo, array $permissions): void
{
    $currentPermissions = userPermissions($pdo, (string)($_SESSION['user_email'] ?? ''));
    if (array_diff($permissions, $currentPermissions)) {
        throw new ApiException('No puedes asignar permisos que tu propio rol no tiene.', 403);
    }
}

function migrateAppSettingsSchema(PDO $pdo): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $stmt = $pdo->prepare("SELECT 1 FROM information_schema.tables WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'app_settings'");
    } else {
        $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'app_settings'");
    }
    $stmt->execute();
    $hasLegacyTable = $stmt->fetchColumn() !== false;
    $stmt->closeCursor();
    if (!$hasLegacyTable) {
        return;
    }

    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $pdo->exec('INSERT IGNORE INTO settings(name, `value`) SELECT setting_key, setting_value FROM app_settings');
    } else {
        $pdo->exec('INSERT OR IGNORE INTO settings(name, `value`) SELECT setting_key, setting_value FROM app_settings');
    }
    $pdo->exec('DROP TABLE app_settings');
}

function migrateFiadoItemsTable(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql) {
        $stmt = $pdo->prepare("SELECT TABLE_NAME FROM information_schema.tables WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?)");
    } else {
        $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name IN (?, ?)");
    }
    $stmt->execute(['fiado_items', 'fiado_products']);
    $tables = array_fill_keys(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    $stmt->closeCursor();
    $hasLegacyTable = isset($tables['fiado_items']);
    $hasCurrentTable = isset($tables['fiado_products']);

    if ($hasLegacyTable && $hasCurrentTable) {
        throw new RuntimeException('Existen las tablas fiado_items y fiado_products; no se puede migrar sin arriesgar datos.');
    }
    if ($hasLegacyTable) {
        $pdo->exec('ALTER TABLE fiado_items RENAME TO fiado_products');
    }
}

function migrateFiadoComboTables(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql) {
        $stmt = $pdo->prepare('SELECT TABLE_NAME FROM information_schema.tables WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?, ?, ?)');
    } else {
        $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name IN (?, ?, ?, ?)");
    }
    $stmt->execute(['fiado_combo_items', 'fiado_combos', 'fiado_combo_item_products', 'fiado_combo_products']);
    $tables = array_fill_keys(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    $stmt->closeCursor();

    $renames = [
        'fiado_combo_items' => 'fiado_combos',
        'fiado_combo_item_products' => 'fiado_combo_products',
    ];
    foreach ($renames as $legacyTable => $currentTable) {
        if (isset($tables[$legacyTable], $tables[$currentTable])) {
            throw new RuntimeException("Existen las tablas {$legacyTable} y {$currentTable}; no se puede migrar sin arriesgar datos.");
        }
    }
    foreach ($renames as $legacyTable => $currentTable) {
        if (isset($tables[$legacyTable])) {
            $pdo->exec("ALTER TABLE {$legacyTable} RENAME TO {$currentTable}");
        }
    }
    if (!$mysql) {
        foreach (['idx_fiado_combo_items_fiado', 'idx_fiado_combo_items_combo', 'idx_fiado_combo_item_products_product'] as $index) {
            $pdo->exec("DROP INDEX IF EXISTS {$index}");
        }
    }
}

function migrateProductionRecipeTables(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql) {
        $stmt = $pdo->prepare('SELECT TABLE_NAME FROM information_schema.tables WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?, ?, ?)');
    } else {
        $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name IN (?, ?, ?, ?)");
    }
    $stmt->execute(['production_recipes', 'recipes', 'production_recipe_inputs', 'recipe_inputs']);
    $tables = array_fill_keys(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    $stmt->closeCursor();

    $renames = [
        'production_recipes' => 'recipes',
        'production_recipe_inputs' => 'recipe_inputs',
    ];
    foreach ($renames as $legacyTable => $currentTable) {
        if (isset($tables[$legacyTable], $tables[$currentTable])) {
            throw new RuntimeException("Existen las tablas {$legacyTable} y {$currentTable}; no se puede migrar sin arriesgar datos.");
        }
    }
    foreach ($renames as $legacyTable => $currentTable) {
        if (isset($tables[$legacyTable])) {
            $pdo->exec("ALTER TABLE {$legacyTable} RENAME TO {$currentTable}");
            unset($tables[$legacyTable]);
            $tables[$currentTable] = true;
        }
    }

    if (isset($tables['recipe_inputs'])) {
        if ($mysql) {
            $columns = array_fill_keys(array_map('strval', array_column($pdo->query('SHOW COLUMNS FROM recipe_inputs')->fetchAll(), 'Field')), true);
        } else {
            $columns = array_fill_keys(array_map('strval', array_column($pdo->query('PRAGMA table_info(recipe_inputs)')->fetchAll(), 'name')), true);
        }
        if (isset($columns['production_product_name'], $columns['recipe_product_name'])) {
            throw new RuntimeException('recipe_inputs contiene production_product_name y recipe_product_name; no se puede migrar sin arriesgar datos.');
        }
        if (isset($columns['production_product_name'])) {
            if ($mysql) {
                $pdo->exec('ALTER TABLE recipe_inputs CHANGE COLUMN production_product_name recipe_product_name VARCHAR(180) NOT NULL');
            } else {
                $pdo->exec('ALTER TABLE recipe_inputs RENAME COLUMN production_product_name TO recipe_product_name');
            }
        }
    }

    if (!$mysql) {
        $pdo->exec('DROP INDEX IF EXISTS idx_production_recipe_inputs_product');
        return;
    }
    if (!isset($tables['recipe_inputs'])) {
        return;
    }

    $indexes = array_fill_keys(array_map('strval', array_column($pdo->query('SHOW INDEX FROM recipe_inputs')->fetchAll(), 'Key_name')), true);
    $hasLegacyIndex = isset($indexes['idx_production_recipe_inputs_product']);
    $hasCurrentIndex = isset($indexes['idx_recipe_inputs_product']);
    if ($hasLegacyIndex && $hasCurrentIndex) {
        $pdo->exec('ALTER TABLE recipe_inputs DROP INDEX idx_production_recipe_inputs_product');
    } elseif ($hasLegacyIndex) {
        $pdo->exec('ALTER TABLE recipe_inputs DROP INDEX idx_production_recipe_inputs_product, ADD KEY idx_recipe_inputs_product (input_product_name)');
    } elseif (!$hasCurrentIndex) {
        $pdo->exec('ALTER TABLE recipe_inputs ADD KEY idx_recipe_inputs_product (input_product_name)');
    }
}

function migratePurchaseTables(PDO $pdo): void
{
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($mysql) {
        $stmt = $pdo->prepare('SELECT TABLE_NAME FROM information_schema.tables WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (?, ?, ?, ?)');
    } else {
        $stmt = $pdo->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND name IN (?, ?, ?, ?)");
    }
    $stmt->execute(['purchase_combo_items', 'purchase_combos', 'purchase_items', 'purchase_products']);
    $tables = array_fill_keys(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    $stmt->closeCursor();

    $renames = [
        'purchase_combo_items' => 'purchase_combos',
        'purchase_items' => 'purchase_products',
    ];
    foreach ($renames as $legacyTable => $currentTable) {
        if (isset($tables[$legacyTable], $tables[$currentTable])) {
            throw new RuntimeException("Existen las tablas {$legacyTable} y {$currentTable}; no se puede migrar sin arriesgar datos.");
        }
    }
    foreach ($renames as $legacyTable => $currentTable) {
        if (isset($tables[$legacyTable])) {
            $pdo->exec("ALTER TABLE {$legacyTable} RENAME TO {$currentTable}");
        }
    }

    if (!$mysql) {
        foreach ([
            'idx_purchase_combo_items_purchase',
            'idx_purchase_combo_items_combo',
            'idx_purchase_items_purchase',
            'idx_purchase_items_combo_item',
        ] as $index) {
            $pdo->exec("DROP INDEX IF EXISTS {$index}");
        }
    }
}

function initializeSqliteSchema(PDO $pdo): void
{
    $pdo->exec('PRAGMA foreign_keys = ON');
    migrateFiadoItemsTable($pdo);
    migrateFiadoComboTables($pdo);
    migrateProductionRecipeTables($pdo);
    migratePurchaseTables($pdo);
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS roles (
            name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
            is_system INTEGER NOT NULL DEFAULT 0 CHECK(is_system IN (0, 1))
        );
        CREATE TABLE IF NOT EXISTS role_permissions (
            role_name TEXT NOT NULL REFERENCES roles(name) ON UPDATE CASCADE ON DELETE CASCADE,
            permission TEXT NOT NULL,
            PRIMARY KEY (role_name, permission)
        );
        CREATE TABLE IF NOT EXISTS users (
            email TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
            role_name TEXT NULL REFERENCES roles(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            is_active INTEGER NOT NULL DEFAULT 1 CHECK(is_active IN (0, 1))
        );
        CREATE TABLE IF NOT EXISTS settings (
            name TEXT PRIMARY KEY NOT NULL,
            `value` TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS categories (
            name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL
        );
        CREATE TABLE IF NOT EXISTS suppliers (
            rif TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
            name TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS clients (
            nickname TEXT PRIMARY KEY COLLATE NOCASE NOT NULL
        );
        CREATE TABLE IF NOT EXISTS products (
            code TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
            name TEXT UNIQUE COLLATE NOCASE NOT NULL,
            fiado_price_usd REAL NOT NULL DEFAULT 0,
            sale_price_usd REAL NOT NULL DEFAULT 0,
            initial_stock REAL NOT NULL DEFAULT 0 CHECK(initial_stock >= 0),
            category_name TEXT REFERENCES categories(name) ON UPDATE CASCADE ON DELETE SET NULL,
            brand_name TEXT REFERENCES brands(name) ON UPDATE CASCADE ON DELETE SET NULL,
            presentation TEXT NOT NULL DEFAULT '',
            aliases TEXT NOT NULL DEFAULT '[]'
        );
        CREATE TABLE IF NOT EXISTS purchases (
            id TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
            supplier_rif TEXT NOT NULL REFERENCES suppliers(rif) ON UPDATE CASCADE ON DELETE RESTRICT,
            date TEXT NOT NULL,
            time TEXT NOT NULL,
            exchange_rate REAL NOT NULL,
            customer_name TEXT NOT NULL,
            vat_usd REAL NOT NULL DEFAULT 0
        );
        CREATE TABLE IF NOT EXISTS purchase_products (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            purchase_id TEXT NOT NULL REFERENCES purchases(id) ON UPDATE CASCADE ON DELETE CASCADE,
            product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            quantity REAL NOT NULL,
            subtotal REAL NOT NULL,
            currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS'))
        );
        CREATE TABLE IF NOT EXISTS purchase_payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            purchase_id TEXT NOT NULL REFERENCES purchases(id) ON UPDATE CASCADE ON DELETE CASCADE,
            amount REAL NOT NULL,
            currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS')),
            exchange_rate REAL NOT NULL,
            paid_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS fiados (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            client_nickname TEXT NOT NULL REFERENCES clients(nickname) ON UPDATE CASCADE ON DELETE RESTRICT,
            date TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS fiado_products (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            fiado_id INTEGER NOT NULL REFERENCES fiados(id) ON DELETE CASCADE,
            product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            quantity REAL NOT NULL,
            product_fiado_price_usd REAL NOT NULL
        );
        CREATE TABLE IF NOT EXISTS fiado_payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            fiado_id INTEGER NOT NULL REFERENCES fiados(id) ON DELETE CASCADE,
            amount REAL NOT NULL,
            currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS')),
            exchange_rate REAL NOT NULL,
            paid_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS productions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            date TEXT NOT NULL,
            quantity REAL NOT NULL
        );
        CREATE TABLE IF NOT EXISTS production_inputs (
            production_id INTEGER NOT NULL REFERENCES productions(id) ON DELETE CASCADE,
            product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            quantity REAL NOT NULL CHECK(quantity > 0),
            unit_cost_usd REAL NOT NULL DEFAULT 0,
            PRIMARY KEY (production_id, product_name)
        );
        CREATE TABLE IF NOT EXISTS recipes (
            product_name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE CASCADE
        );
        CREATE TABLE IF NOT EXISTS recipe_inputs (
            recipe_product_name TEXT NOT NULL REFERENCES recipes(product_name) ON UPDATE CASCADE ON DELETE CASCADE,
            input_product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
            quantity REAL NOT NULL CHECK(quantity > 0),
            PRIMARY KEY (recipe_product_name, input_product_name)
        );
        SQL);
    migrateAppSettingsSchema($pdo);
    $pdo->exec("INSERT OR IGNORE INTO settings(name, value) VALUES ('brand_name', 'la bodeguita')");
    ensureProductPricingColumns($pdo);
    ensureProductCategoryColumn($pdo);
    ensureProductMetadataColumns($pdo);
    ensureProductIdentityColumns($pdo);
    ensureBrandSchema($pdo);
    ensureProductInitialStockColumn($pdo);
    removeUserNameColumn($pdo);
    ensureUserActiveColumn($pdo);
    ensureProductionInputs($pdo);
    ensureComboSchema($pdo);
    ensureWithdrawalSchema($pdo);
    ensurePurchaseComboSchema($pdo);
    ensureSalesSchema($pdo);
    ensureRoleSchema($pdo);
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_products_brand_name ON products(brand_name)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_purchases_date ON purchases(date)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_fiados_date ON fiados(date)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_productions_date ON productions(date)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_productions_product ON productions(product_name)');
}

function initializeMysqlSchema(PDO $pdo): void
{
    migrateFiadoItemsTable($pdo);
    migrateFiadoComboTables($pdo);
    migrateProductionRecipeTables($pdo);
    migratePurchaseTables($pdo);
    $tables = [
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS roles (
                name VARCHAR(80) NOT NULL,
                is_system TINYINT(1) NOT NULL DEFAULT 0,
                PRIMARY KEY (name)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS role_permissions (
                role_name VARCHAR(80) NOT NULL,
                permission VARCHAR(40) NOT NULL,
                PRIMARY KEY (role_name, permission),
                CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_name) REFERENCES roles(name) ON UPDATE CASCADE ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS users (
                email VARCHAR(180) NOT NULL,
                role_name VARCHAR(80) NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                PRIMARY KEY (email),
                KEY idx_users_role_name (role_name),
                CONSTRAINT fk_users_role FOREIGN KEY (role_name) REFERENCES roles(name) ON UPDATE CASCADE ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS settings (
                name VARCHAR(64) NOT NULL,
                `value` VARCHAR(255) NOT NULL,
                PRIMARY KEY (name)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS suppliers (
                rif VARCHAR(40) NOT NULL,
                name VARCHAR(180) NOT NULL,
                PRIMARY KEY (rif)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS clients (
                nickname VARCHAR(80) NOT NULL,
                PRIMARY KEY (nickname)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS categories (
                name VARCHAR(100) NOT NULL,
                PRIMARY KEY (name)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS brands (
                name VARCHAR(100) NOT NULL,
                PRIMARY KEY (name)
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS products (
                code VARCHAR(80) NOT NULL,
                name VARCHAR(180) NOT NULL,
                fiado_price_usd DOUBLE NOT NULL DEFAULT 0,
                sale_price_usd DOUBLE NOT NULL DEFAULT 0,
                initial_stock DOUBLE NOT NULL DEFAULT 0,
                category_name VARCHAR(100) NULL,
                brand_name VARCHAR(100) NULL,
                presentation VARCHAR(80) NOT NULL DEFAULT '',
                aliases TEXT NULL,
                PRIMARY KEY (code),
                UNIQUE KEY uq_products_product_key (name),
                KEY idx_products_brand_name (brand_name),
                CONSTRAINT fk_products_brand FOREIGN KEY (brand_name) REFERENCES brands(name) ON UPDATE CASCADE ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS purchases (
                id VARCHAR(60) NOT NULL,
                supplier_rif VARCHAR(40) NOT NULL,
                date DATE NOT NULL,
                time VARCHAR(5) NOT NULL,
                exchange_rate DOUBLE NOT NULL,
                customer_name VARCHAR(180) NOT NULL,
                vat_usd DOUBLE NOT NULL DEFAULT 0,
                PRIMARY KEY (id),
                KEY idx_purchases_date (date),
                CONSTRAINT fk_purchases_supplier FOREIGN KEY (supplier_rif) REFERENCES suppliers(rif) ON UPDATE CASCADE ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS purchase_products (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                purchase_id VARCHAR(60) NOT NULL,
                product_name VARCHAR(180) NOT NULL,
                quantity DOUBLE NOT NULL,
                subtotal DOUBLE NOT NULL,
                currency VARCHAR(3) NOT NULL,
                PRIMARY KEY (id),
                KEY idx_purchase_products_purchase (purchase_id),
                CONSTRAINT fk_purchase_products_purchase FOREIGN KEY (purchase_id) REFERENCES purchases(id) ON UPDATE CASCADE ON DELETE CASCADE,
                CONSTRAINT fk_purchase_products_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS purchase_payments (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                purchase_id VARCHAR(60) NOT NULL,
                amount DOUBLE NOT NULL,
                currency VARCHAR(3) NOT NULL,
                exchange_rate DOUBLE NOT NULL,
                paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_purchase_payments_purchase (purchase_id),
                CONSTRAINT fk_purchase_payments_purchase FOREIGN KEY (purchase_id) REFERENCES purchases(id) ON UPDATE CASCADE ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS fiados (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                client_nickname VARCHAR(80) NOT NULL,
                date DATE NOT NULL,
                PRIMARY KEY (id),
                KEY idx_fiados_date (date),
                CONSTRAINT fk_fiados_client FOREIGN KEY (client_nickname) REFERENCES clients(nickname) ON UPDATE CASCADE ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS fiado_products (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                fiado_id BIGINT UNSIGNED NOT NULL,
                product_name VARCHAR(180) NOT NULL,
                quantity DOUBLE NOT NULL,
                product_fiado_price_usd DOUBLE NOT NULL,
                PRIMARY KEY (id),
                KEY idx_fiado_products_fiado (fiado_id),
                CONSTRAINT fk_fiado_products_fiado FOREIGN KEY (fiado_id) REFERENCES fiados(id) ON DELETE CASCADE,
                CONSTRAINT fk_fiado_products_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS fiado_payments (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                fiado_id BIGINT UNSIGNED NOT NULL,
                amount DOUBLE NOT NULL,
                currency VARCHAR(3) NOT NULL,
                exchange_rate DOUBLE NOT NULL,
                paid_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY idx_fiado_payments_fiado (fiado_id),
                CONSTRAINT fk_fiado_payments_fiado FOREIGN KEY (fiado_id) REFERENCES fiados(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS productions (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                product_name VARCHAR(180) NOT NULL,
                date DATE NOT NULL,
                quantity DOUBLE NOT NULL,
                PRIMARY KEY (id),
                KEY idx_productions_date (date),
                KEY idx_productions_product (product_name),
                CONSTRAINT fk_productions_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS production_inputs (
                production_id BIGINT UNSIGNED NOT NULL,
                product_name VARCHAR(180) NOT NULL,
                quantity DOUBLE NOT NULL,
                unit_cost_usd DOUBLE NOT NULL DEFAULT 0,
                PRIMARY KEY (production_id, product_name),
                KEY idx_production_inputs_product (product_name),
                CONSTRAINT fk_production_inputs_production FOREIGN KEY (production_id) REFERENCES productions(id) ON DELETE CASCADE,
                CONSTRAINT fk_production_inputs_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS recipes (
                product_name VARCHAR(180) NOT NULL,
                PRIMARY KEY (product_name),
                CONSTRAINT fk_recipes_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
        <<<'SQL'
            CREATE TABLE IF NOT EXISTS recipe_inputs (
                recipe_product_name VARCHAR(180) NOT NULL,
                input_product_name VARCHAR(180) NOT NULL,
                quantity DOUBLE NOT NULL,
                PRIMARY KEY (recipe_product_name, input_product_name),
                KEY idx_recipe_inputs_product (input_product_name),
                CONSTRAINT fk_recipe_inputs_recipe FOREIGN KEY (recipe_product_name) REFERENCES recipes(product_name) ON UPDATE CASCADE ON DELETE CASCADE,
                CONSTRAINT fk_recipe_inputs_product FOREIGN KEY (input_product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
            ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            SQL,
    ];

    foreach ($tables as $table) {
        $pdo->exec($table);
    }
    migrateAppSettingsSchema($pdo);
    $pdo->exec("INSERT IGNORE INTO settings(name, value) VALUES ('brand_name', 'la bodeguita')");
    ensureProductPricingColumns($pdo);
    ensureProductCategoryColumn($pdo);
    ensureProductMetadataColumns($pdo);
    ensureProductIdentityColumns($pdo);
    ensureBrandSchema($pdo);
    ensureProductInitialStockColumn($pdo);
    removeUserNameColumn($pdo);
    ensureUserActiveColumn($pdo);
    ensureProductionInputs($pdo);
    ensureComboSchema($pdo);
    ensureWithdrawalSchema($pdo);
    ensurePurchaseComboSchema($pdo);
    ensureSalesSchema($pdo);
    ensureRoleSchema($pdo);
}

function db(): PDO
{
    static $pdo;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $config = localConfig();
    $database = is_array($config['database'] ?? null) ? $config['database'] : [];
    $environmentDsn = trim((string)(getenv('BODEGA_DB_DSN') ?: ''));
    $environmentDriver = trim((string)(getenv('BODEGA_DB_DRIVER') ?: ''));
    $configuredPath = trim((string)(getenv('BODEGA_DB_PATH') ?: ''));
    $configuredDsn = trim((string)($database['dsn'] ?? ''));
    $dsn = $environmentDsn !== '' ? $environmentDsn : $configuredDsn;
    $driver = strtolower($environmentDriver !== ''
        ? $environmentDriver
        : ($environmentDsn !== ''
            ? (string)strstr($environmentDsn, ':', true)
            : ($configuredPath !== '' ? 'sqlite' : ($configuredDsn !== '' ? (string)strstr($configuredDsn, ':', true) : ($database['driver'] ?? 'sqlite')))));

    if ($driver === 'mysql') {
        if ($dsn === '') {
            $host = trim((string)(getenv('BODEGA_DB_HOST') ?: ($database['host'] ?? '')));
            $name = trim((string)(getenv('BODEGA_DB_NAME') ?: ($database['name'] ?? '')));
            $port = (int)(getenv('BODEGA_DB_PORT') ?: ($database['port'] ?? 3306));
            $charset = trim((string)($database['charset'] ?? 'utf8mb4'));
            if ($host === '' || $name === '' || $port < 1 || !preg_match('/\A[a-zA-Z0-9_]+\z/', $charset)) {
                throw new RuntimeException('La configuración de conexión MySQL está incompleta.');
            }
            $dsn = "mysql:host={$host};port={$port};dbname={$name};charset={$charset}";
        }
        $username = (string)(getenv('BODEGA_DB_USER') ?: ($database['username'] ?? ''));
        $password = (string)(getenv('BODEGA_DB_PASSWORD') ?: ($database['password'] ?? ''));
    } elseif ($driver === 'sqlite') {
        $databasePath = $configuredPath !== '' ? $configuredPath : ($database['path'] ?? __DIR__ . '/storage/bodega.sqlite');
        $dsn = $dsn !== '' ? $dsn : 'sqlite:' . $databasePath;
        $username = null;
        $password = null;
    } else {
        throw new RuntimeException('El controlador de base de datos configurado no es compatible.');
    }

    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    if ($driver === 'sqlite') {
        initializeSqliteSchema($pdo);
    } else {
        initializeMysqlSchema($pdo);
    }

    return $pdo;
}

function quoteDatabaseIdentifier(PDO $pdo, string $identifier): string
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }
    return '"' . str_replace('"', '""', $identifier) . '"';
}

function databaseBackupTables(PDO $pdo): array
{
    $applicationTables = [
        'roles', 'role_permissions', 'users', 'settings', 'categories', 'suppliers', 'clients', 'products',
        'purchases', 'purchase_products', 'purchase_payments', 'fiados', 'fiado_products',
        'fiado_payments', 'productions', 'production_inputs', 'recipes', 'recipe_inputs',
        'withdrawals', 'withdrawal_products', 'withdrawal_combos', 'withdrawal_combo_products',
        'combos', 'combo_products', 'fiado_combos', 'fiado_combo_products', 'purchase_combos', 'sales',
        'sale_payments', 'sale_products', 'sale_combos', 'sale_combo_products', 'brands',
    ];
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $rows = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);
        $existingTables = array_values(array_map(
            static fn(array $row): string => (string)$row[0],
            array_filter($rows, static fn(array $row): bool => ($row[1] ?? '') === 'BASE TABLE')
        ));
    } else {
        $existingTables = array_map('strval', $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN));
    }
    if (array_diff($applicationTables, $existingTables)) {
        throw new RuntimeException('No están disponibles todas las tablas de la aplicación para respaldar la base de datos.');
    }
    $tables = $applicationTables;
    sort($tables, SORT_STRING);
    return $tables;
}

function databaseBackupColumns(PDO $pdo, string $table): array
{
    $quotedTable = quoteDatabaseIdentifier($pdo, $table);
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        return array_map('strval', array_column($pdo->query("SHOW COLUMNS FROM {$quotedTable}")->fetchAll(), 'Field'));
    }
    return array_map('strval', array_column($pdo->query("PRAGMA table_info({$quotedTable})")->fetchAll(), 'name'));
}

function databaseBackupOrder(PDO $pdo, array $tables): array
{
    $available = array_fill_keys($tables, true);
    $dependencies = array_fill_keys($tables, []);
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $references = $pdo->query(<<<'SQL'
            SELECT TABLE_NAME, REFERENCED_TABLE_NAME
            FROM information_schema.KEY_COLUMN_USAGE
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL
            SQL)->fetchAll();
        foreach ($references as $reference) {
            $table = (string)$reference['TABLE_NAME'];
            $parent = (string)$reference['REFERENCED_TABLE_NAME'];
            if (isset($available[$table], $available[$parent]) && $table !== $parent) {
                $dependencies[$table][$parent] = true;
            }
        }
    } else {
        foreach ($tables as $table) {
            $quotedTable = quoteDatabaseIdentifier($pdo, $table);
            foreach ($pdo->query("PRAGMA foreign_key_list({$quotedTable})")->fetchAll() as $reference) {
                $parent = (string)$reference['table'];
                if (isset($available[$parent]) && $table !== $parent) {
                    $dependencies[$table][$parent] = true;
                }
            }
        }
    }

    $ordered = [];
    $visited = [];
    $visiting = [];
    $visit = function (string $table) use (&$visit, &$ordered, &$visited, &$visiting, $dependencies): void {
        if (isset($visited[$table])) {
            return;
        }
        if (isset($visiting[$table])) {
            throw new ApiException('El esquema contiene una relación circular que no se puede restaurar.');
        }
        $visiting[$table] = true;
        foreach (array_keys($dependencies[$table]) as $parent) {
            $visit($parent);
        }
        unset($visiting[$table]);
        $visited[$table] = true;
        $ordered[] = $table;
    };
    foreach ($tables as $table) {
        $visit($table);
    }
    return $ordered;
}

function createDatabaseBackup(PDO $pdo): array
{
    $tables = [];
    foreach (databaseBackupTables($pdo) as $table) {
        $columns = databaseBackupColumns($pdo, $table);
        $quotedTable = quoteDatabaseIdentifier($pdo, $table);
        $tables[$table] = [
            'columns' => $columns,
            'rows' => $pdo->query("SELECT * FROM {$quotedTable}")->fetchAll(PDO::FETCH_NUM),
        ];
    }
    return [
        'format' => 'bodega-backup',
        'version' => 1,
        'driver' => (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME),
        'created_at' => gmdate(DATE_ATOM),
        'tables' => $tables,
    ];
}

function restoreDatabaseBackup(PDO $pdo, array $backup): void
{
    $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if (($backup['format'] ?? null) !== 'bodega-backup' || ($backup['version'] ?? null) !== 1
        || ($backup['driver'] ?? null) !== $driver || !is_array($backup['tables'] ?? null)) {
        throw new ApiException('El archivo no es un respaldo compatible con esta base de datos.');
    }

    $currentTables = databaseBackupTables($pdo);
    $backupTables = array_keys($backup['tables']);
    sort($backupTables, SORT_STRING);
    if ($backupTables !== $currentTables) {
        throw new ApiException('El respaldo no contiene todas las tablas de esta versión de la aplicación.');
    }

    foreach ($currentTables as $table) {
        $storedTable = $backup['tables'][$table];
        if (!is_array($storedTable) || !is_array($storedTable['columns'] ?? null)
            || !array_is_list($storedTable['columns']) || $storedTable['columns'] !== databaseBackupColumns($pdo, $table)
            || !is_array($storedTable['rows'] ?? null) || !array_is_list($storedTable['rows'])) {
            throw new ApiException('La estructura del respaldo no coincide con la base de datos actual.');
        }
        foreach ($storedTable['rows'] as $row) {
            if (!is_array($row) || !array_is_list($row) || count($row) !== count($storedTable['columns'])) {
                throw new ApiException('El respaldo contiene filas con una estructura inválida.');
            }
            foreach ($row as $value) {
                if (!is_scalar($value) && $value !== null) {
                    throw new ApiException('El respaldo contiene valores que no son válidos.');
                }
            }
        }
    }

    $orderedTables = databaseBackupOrder($pdo, $currentTables);
    try {
        $pdo->beginTransaction();
        foreach (array_reverse($orderedTables) as $table) {
            $quotedTable = quoteDatabaseIdentifier($pdo, $table);
            $pdo->exec("DELETE FROM {$quotedTable}");
        }
        if ($driver === 'sqlite' && $pdo->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'sqlite_sequence'")->fetchColumn()) {
            $pdo->exec('DELETE FROM sqlite_sequence');
        }

        foreach ($orderedTables as $table) {
            $columns = $backup['tables'][$table]['columns'];
            $rows = $backup['tables'][$table]['rows'];
            if (!$rows) {
                continue;
            }
            $quotedTable = quoteDatabaseIdentifier($pdo, $table);
            $quotedColumns = implode(', ', array_map(static fn(string $column): string => quoteDatabaseIdentifier($pdo, $column), $columns));
            $placeholders = implode(', ', array_fill(0, count($columns), '?'));
            $insert = $pdo->prepare("INSERT INTO {$quotedTable} ({$quotedColumns}) VALUES ({$placeholders})");
            foreach ($rows as $row) {
                $insert->execute($row);
            }
        }
        if ($driver === 'sqlite' && $pdo->query('PRAGMA foreign_key_check')->fetch()) {
            throw new ApiException('El respaldo contiene relaciones inválidas. No se aplicaron cambios.');
        }
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($error instanceof ApiException) {
            throw $error;
        }
        throw new ApiException('El respaldo contiene datos incompatibles. No se aplicaron cambios.');
    }
}

function getBrandName(PDO $pdo): string
{
    $stmt = $pdo->prepare("SELECT `value` FROM settings WHERE name = 'brand_name'");
    $stmt->execute();
    $name = $stmt->fetchColumn();
    return is_string($name) && trim($name) !== '' ? $name : 'la bodeguita';
}

function getExchangeRate(PDO $pdo): float
{
    $stmt = $pdo->prepare("SELECT `value` FROM settings WHERE name = 'exchange_rate'");
    $stmt->execute();
    $rate = $stmt->fetchColumn();
    return is_numeric($rate) && (float)$rate > 0 ? (float)$rate : 36.5;
}

function saveExchangeRate(PDO $pdo, array $data): float
{
    $rate = numberValue(['rate' => decimalInput($data['rate'] ?? null)], 'rate', 0.000001, 999999999);
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $stmt = $pdo->prepare("INSERT INTO settings(name, `value`) VALUES ('exchange_rate', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
    } else {
        $stmt = $pdo->prepare("INSERT INTO settings(name, `value`) VALUES ('exchange_rate', ?) ON CONFLICT(name) DO UPDATE SET `value` = excluded.`value`");
    }
    $stmt->execute([(string)$rate]);
    return $rate;
}

function parseBcvRateResponse(string $response): array
{
    $data = json_decode($response, true);
    if (!is_array($data)) {
        throw new ApiException('La respuesta del BCV no es un JSON válido.', 503);
    }
    $rate = $data['current']['usd'] ?? null;
    $date = $data['current']['date'] ?? '';
    if (!is_numeric($rate) || !is_finite((float)$rate) || (float)$rate <= 0 || (float)$rate > 999999999) {
        throw new ApiException('La respuesta del BCV no contiene una tasa válida.', 503);
    }
    if ($date !== '' && (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date))) {
        throw new ApiException('La fecha de la tasa BCV no es válida.', 503);
    }
    return ['rate' => (float)$rate, 'date' => (string)$date];
}

function fetchBcvRate(): array
{
    $context = stream_context_create(['http' => [
        'method' => 'GET',
        'timeout' => 8,
        'ignore_errors' => true,
        'follow_location' => 0,
        'max_redirects' => 0,
        'header' => "Accept: application/json\r\nUser-Agent: Bodega/1.0\r\n",
    ]]);
    $stream = @fopen('https://rates.dolarvzla.com/bcv/current.json', 'rb', false, $context);
    if ($stream === false) {
        throw new ApiException('No se pudo consultar la tasa BCV. Puedes ingresar la tasa manualmente.', 503);
    }
    $metadata = stream_get_meta_data($stream);
    $status = $metadata['wrapper_data'][0] ?? '';
    $response = stream_get_contents($stream, 16384);
    fclose($stream);
    if (!preg_match('/\s200\s/', $status) || !is_string($response)) {
        throw new ApiException('No se pudo consultar la tasa BCV. Puedes ingresar la tasa manualmente.', 503);
    }
    return parseBcvRateResponse($response);
}

function saveBrandName(PDO $pdo, array $data): string
{
    $name = text($data, 'name', 80);
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $stmt = $pdo->prepare("INSERT INTO settings(name, `value`) VALUES ('brand_name', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
    } else {
        $stmt = $pdo->prepare("INSERT INTO settings(name, `value`) VALUES ('brand_name', ?) ON CONFLICT(name) DO UPDATE SET `value` = excluded.`value`");
    }
    $stmt->execute([$name]);
    return $name;
}

function googleClientId(?string $configPath = null): string
{
    $config = localConfig($configPath);
    $clientId = $config['google_client_id'] ?? null;
    if (is_string($clientId) && trim($clientId) !== '') {
        return trim($clientId);
    }

    return trim((string)(getenv('GOOGLE_CLIENT_ID') ?: ''));
}

function validateGoogleClaims(array $claims, string $clientId, string $expectedNonce): array
{
    $email = strtolower(trim((string)($claims['email'] ?? '')));
    $issuer = (string)($claims['iss'] ?? '');
    $expiresAt = $claims['exp'] ?? null;
    $emailVerified = filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if ($clientId === '' || $expectedNonce === '' || !hash_equals($clientId, (string)($claims['aud'] ?? ''))
        || !in_array($issuer, ['accounts.google.com', 'https://accounts.google.com'], true)
        || !is_numeric($expiresAt) || (int)$expiresAt <= time()
        || !hash_equals($expectedNonce, (string)($claims['nonce'] ?? ''))
        || !$emailVerified || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || !preg_match('/@gmail\.com$/i', $email)
        || trim((string)($claims['sub'] ?? '')) === '') {
        throw new ApiException('No se pudo verificar una cuenta de Google autorizada.', 401);
    }

    $name = trim((string)($claims['name'] ?? ''));
    if ($name === '') {
        $name = strstr($email, '@', true) ?: $email;
    }
    if (mb_strlen($name) > 180) {
        $name = mb_substr($name, 0, 180);
    }

    $picture = $claims['picture'] ?? null;
    $avatarUrl = null;
    if (is_string($picture) && strlen($picture) <= 2048 && filter_var($picture, FILTER_VALIDATE_URL)) {
        $parts = parse_url($picture);
        if (is_array($parts)) {
            $host = strtolower((string)($parts['host'] ?? ''));
            if (($parts['scheme'] ?? '') === 'https'
                && preg_match('/\A(?:[a-z0-9-]+\.)*googleusercontent\.com\z/i', $host)
                && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['port'])) {
                $avatarUrl = $picture;
            }
        }
    }

    return ['sub' => (string)$claims['sub'], 'email' => $email, 'name' => $name, 'avatar_url' => $avatarUrl];
}

function verifyGoogleCredential(string $credential, string $expectedNonce): array
{
    $clientId = googleClientId();
    if ($clientId === '') {
        throw new ApiException('La autenticación con Google no está configurada en el servidor.', 503);
    }
    if ($credential === '' || strlen($credential) > 20000 || !preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $credential)) {
        throw new ApiException('La credencial de Google no es válida.', 401);
    }

    $url = 'https://oauth2.googleapis.com/tokeninfo?id_token=' . rawurlencode($credential);
    $context = stream_context_create(['http' => [
        'method' => 'GET',
        'timeout' => 8,
        'ignore_errors' => true,
        'header' => "Accept: application/json\r\n",
    ]]);
    $response = @file_get_contents($url, false, $context);
    if ($response === false) {
        throw new ApiException('No se pudo contactar a Google para verificar tu cuenta. Inténtalo nuevamente.', 503);
    }
    $claims = json_decode($response, true);
    if (!is_array($claims)) {
        throw new ApiException('Google rechazó la credencial enviada.', 401);
    }
    $segments = explode('.', $credential);
    $payload = strtr($segments[1], '-_', '+/');
    $payload .= str_repeat('=', (4 - strlen($payload) % 4) % 4);
    $tokenClaims = json_decode(base64_decode($payload, true) ?: '', true);
    if (!is_array($tokenClaims)) {
        throw new ApiException('La credencial de Google no es válida.', 401);
    }
    $claims['nonce'] = $tokenClaims['nonce'] ?? '';
    return validateGoogleClaims($claims, $clientId, $expectedNonce);
}

function resolveGoogleUser(PDO $pdo, array $identity): string
{
    $pdo->beginTransaction();
    try {
        $byEmail = $pdo->prepare('SELECT email, is_active FROM users WHERE email = ?');
        $byEmail->execute([$identity['email']]);
        $user = $byEmail->fetch();
        if ($user !== false) {
            if ((int)$user['is_active'] !== 1) {
                throw new ApiException('Esta cuenta está inactiva. Pide a un administrador que la active.', 403);
            }
            $pdo->commit();
            return (string)$user['email'];
        }

        if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() !== 0) {
            throw new ApiException('Esta cuenta de Google no tiene acceso a la bodega. Pide al administrador que la agregue.', 403);
        }

        $insert = $pdo->prepare("INSERT INTO users(email, role_name) VALUES (?, 'Administrador')");
        $insert->execute([$identity['email']]);
        $pdo->commit();
        return (string)$identity['email'];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function input(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (str_contains($contentType, 'application/json')) {
        $decoded = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($decoded)) {
            throw new ApiException('El contenido enviado no es válido.');
        }
        return $decoded;
    }
    return $_POST;
}

function text(array $data, string $key, int $maxLength = 180, bool $required = true): string
{
    $value = trim((string)($data[$key] ?? ''));
    if ($required && $value === '') {
        throw new ApiException('Completa todos los campos obligatorios.');
    }
    if (mb_strlen($value) > $maxLength) {
        throw new ApiException('Uno de los campos supera el máximo permitido.');
    }
    return $value;
}

function numberValue(array $data, string $key, float $minimum, ?float $maximum = null): float
{
    $raw = $data[$key] ?? null;
    if (!is_numeric($raw)) {
        throw new ApiException('Revisa los valores numéricos ingresados.');
    }
    $value = (float)$raw;
    if (!is_finite($value) || $value < $minimum || ($maximum !== null && $value > $maximum)) {
        throw new ApiException('Uno de los valores numéricos está fuera del rango permitido.');
    }
    return $value;
}

function validateProductQuantity(PDO $pdo, string $productName, float $quantity): void
{
    $stmt = $pdo->prepare('SELECT allow_decimals FROM products WHERE name = ?');
    $stmt->execute([$productName]);
    $allowDecimals = $stmt->fetchColumn();
    if ($allowDecimals === false) {
        throw new ApiException('El producto seleccionado ya no existe.', 404);
    }
    if ((int)$allowDecimals !== 1 && abs($quantity - round($quantity)) > 0.0000001) {
        throw new ApiException('Este producto solo admite cantidades enteras.');
    }
}

function optionalNumberValue(array $data, string $key, float $minimum, ?float $maximum = null): ?float
{
    $raw = $data[$key] ?? null;
    if ($raw === null || (is_string($raw) && trim($raw) === '')) {
        return null;
    }
    return numberValue($data, $key, $minimum, $maximum);
}

function decimalInput(mixed $value): mixed
{
    if (!is_string($value)) {
        return $value;
    }
    $value = trim($value);
    if (str_contains($value, ',') && str_contains($value, '.')) {
        throw new ApiException('Revisa los valores numéricos ingresados.');
    }
    return str_replace(',', '.', $value);
}

function validDate(array $data, string $key, bool $required = true): string
{
    $value = text($data, $key, 10, $required);
    if ($value === '' && !$required) {
        return '';
    }
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value) {
        throw new ApiException('La fecha indicada no es válida.');
    }
    return $value;
}

function fiadoReceivablesReport(PDO $pdo, array $filters): array
{
    if (!is_string($filters['from_date'] ?? null) || !is_string($filters['to_date'] ?? null)) {
        throw new ApiException('Indica las fechas inicial y final del informe.');
    }
    $fromDate = validDate($filters, 'from_date');
    $toDate = validDate($filters, 'to_date');
    if ($fromDate > $toDate) {
        throw new ApiException('La fecha inicial no puede ser posterior a la fecha final.');
    }

    $stmt = $pdo->prepare(<<<'SQL'
        SELECT f.id, f.client_nickname AS client_id, c.nickname AS client_name, f.date AS fiado_date,
               COALESCE((SELECT SUM(i.quantity * i.product_fiado_price_usd)
                         FROM fiado_products i WHERE i.fiado_id = f.id), 0) +
               COALESCE((SELECT SUM(i.quantity * i.combo_fiado_price_usd)
                         FROM fiado_combos i WHERE i.fiado_id = f.id), 0) AS total_usd,
               COALESCE((SELECT SUM(CASE WHEN p.currency = 'BS' THEN p.amount / NULLIF(p.exchange_rate, 0) ELSE p.amount END)
                         FROM fiado_payments p WHERE p.fiado_id = f.id), 0) AS paid_usd
        FROM fiados f
        JOIN clients c ON c.nickname = f.client_nickname
        WHERE f.date >= ? AND f.date <= ?
        ORDER BY c.nickname, f.date, f.id
        SQL);
    $stmt->execute([$fromDate, $toDate]);

    $clients = [];
    $fiadoCount = 0;
    $totalBalance = 0.0;
    foreach ($stmt->fetchAll() as $row) {
        $total = round((float)$row['total_usd'], 2);
        $paid = round((float)$row['paid_usd'], 2);
        $balance = round($total - $paid, 2);
        if ($balance <= 0.005) {
            continue;
        }

        $clientId = (string)$row['client_id'];
        $clientKey = mb_strtolower($clientId);
        if (!isset($clients[$clientKey])) {
            $clients[$clientKey] = [
                'client_id' => $clientId,
                'client_name' => (string)$row['client_name'],
                'fiado_count' => 0,
                'balance_usd' => 0.0,
                'fiados' => [],
            ];
        }
        $clients[$clientKey]['fiados'][] = [
            'id' => (int)$row['id'],
            'fiado_date' => (string)$row['fiado_date'],
            'balance_usd' => $balance,
        ];
        $clients[$clientKey]['fiado_count']++;
        $clients[$clientKey]['balance_usd'] += $balance;
        $fiadoCount++;
        $totalBalance += $balance;
    }

    foreach ($clients as &$client) {
        $client['balance_usd'] = round($client['balance_usd'], 2);
    }
    unset($client);

    return [
        'from_date' => $fromDate,
        'to_date' => $toDate,
        'client_count' => count($clients),
        'fiado_count' => $fiadoCount,
        'balance_usd' => round($totalBalance, 2),
        'clients' => array_values($clients),
    ];
}

function requireAuth(): void
{
    if (empty($_SESSION['user_email'])) {
        throw new ApiException('Tu sesión ha expirado. Inicia sesión nuevamente.', 401);
    }
}

function requireActiveUser(PDO $pdo): void
{
    requireAuth();
    $stmt = $pdo->prepare('SELECT is_active FROM users WHERE email = ?');
    $stmt->execute([(string)$_SESSION['user_email']]);
    if ((int)$stmt->fetchColumn() !== 1) {
        throw new ApiException('Tu cuenta está inactiva o ya no tiene acceso a la bodega.', 403);
    }
}

function verifyCsrf(): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) {
        throw new ApiException('La sesión de seguridad expiró. Recarga la página e inténtalo otra vez.', 419);
    }
}

function makeCsrf(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function publicUser(PDO $pdo, string $email, array $profile = []): ?array
{
    $stmt = $pdo->prepare('SELECT email, role_name, is_active FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    if (!$user) {
        return null;
    }
    $userEmail = (string)$user['email'];
    $name = trim((string)($profile['name'] ?? ''));
    return [
        'email' => $userEmail,
        'name' => $name !== '' ? $name : (strstr($userEmail, '@', true) ?: $userEmail),
        'avatar_url' => is_string($profile['avatar_url'] ?? null) ? $profile['avatar_url'] : null,
        'role_name' => (string)$user['role_name'],
        'is_active' => (int)$user['is_active'],
        'permissions' => getRolePermissions($pdo, (string)$user['role_name']),
    ];
}

function dashboardOverview(array $data): array
{
    $purchases = $data['purchases'];
    $sales = $data['sales'];
    $fiados = $data['fiados'];
    $products = $data['products'];
    $productions = $data['productions'];
    $withdrawals = $data['withdrawals'];
    $latest = [];
    foreach ($purchases as $item) {
        $latest[] = [
            'type' => 'purchase', 'id' => $item['id'], 'supplier_name' => $item['supplier_name'],
            'item_count' => count($item['items']), 'purchase_date' => $item['purchase_date'],
            'total_usd' => $item['total_usd'],
        ];
    }
    foreach ($sales as $item) {
        $latest[] = [
            'type' => 'sale', 'id' => $item['id'], 'item_count' => $item['item_count'],
            'sale_date' => $item['sale_date'], 'total_usd' => $item['total_usd'],
        ];
    }
    foreach ($fiados as $item) {
        $latest[] = [
            'type' => 'fiado', 'id' => $item['id'], 'client_name' => $item['client_name'],
            'item_count' => count($item['items']), 'fiado_date' => $item['fiado_date'],
            'balance_usd' => $item['balance_usd'],
        ];
    }
    foreach ($productions as $item) {
        $latest[] = [
            'type' => 'production', 'id' => $item['id'], 'product_name' => $item['product_name'],
            'quantity' => $item['quantity'], 'production_date' => $item['production_date'],
            'total_cost_usd' => $item['total_cost_usd'],
        ];
    }
    foreach ($withdrawals as $item) {
        $latest[] = [
            'type' => 'withdrawal', 'id' => $item['id'], 'product_name' => $item['product_name'],
            'item_type' => $item['item_type'], 'quantity' => $item['quantity'], 'reason' => $item['reason'],
            'withdrawal_date' => $item['withdrawal_date'],
        ];
    }
    usort($latest, static function (array $a, array $b): int {
        $dateA = (string)($a['purchase_date'] ?? $a['sale_date'] ?? $a['fiado_date'] ?? $a['production_date'] ?? $a['withdrawal_date'] ?? '');
        $dateB = (string)($b['purchase_date'] ?? $b['sale_date'] ?? $b['fiado_date'] ?? $b['production_date'] ?? $b['withdrawal_date'] ?? '');
        return $dateB <=> $dateA ?: ((int)$b['id'] <=> (int)$a['id']);
    });

    $clientsWithOpenFiados = [];
    foreach ($fiados as $fiado) {
        $clientId = (string)($fiado['client_id'] ?? '');
        if ($clientId !== '' && (float)$fiado['balance_usd'] > 0.005) {
            $clientsWithOpenFiados[$clientId] = true;
        }
    }

    $supplierPurchaseCounts = [];
    foreach ($purchases as $purchase) {
        $supplierId = (string)($purchase['supplier_id'] ?? '');
        if ($supplierId === '') {
            continue;
        }
        if (!isset($supplierPurchaseCounts[$supplierId])) {
            $supplierPurchaseCounts[$supplierId] = ['name' => (string)$purchase['supplier_name'], 'count' => 0];
        }
        $supplierPurchaseCounts[$supplierId]['count']++;
    }
    $rankedSuppliers = array_values($supplierPurchaseCounts);
    usort($rankedSuppliers, static fn(array $a, array $b): int => $b['count'] <=> $a['count'] ?: strcasecmp($a['name'], $b['name']));
    $mostFrequentSupplier = $rankedSuppliers[0] ?? null;

    return [
        'fiados_paid_usd' => array_sum(array_column($fiados, 'paid_usd')),
        'fiados_balance_usd' => array_sum(array_map(static fn(array $item): float => max(0, (float)$item['balance_usd']), $fiados)),
        'fiados_open_count' => count(array_filter($fiados, static fn(array $item): bool => (float)$item['balance_usd'] > 0.005)),
        'fiados_count' => count($fiados),
        'products_stock' => array_sum(array_column($products, 'stock')),
        'products_count' => count($products),
        'low_stock_count' => count(array_filter($products, static fn(array $item): bool => (float)$item['stock'] < 5)),
        'purchases_total_usd' => array_sum(array_map(static fn(array $item): float => (float)($item['total_usd'] ?? 0), $purchases)),
        'purchases_count' => count($purchases),
        'sales_total_usd' => array_sum(array_map(static fn(array $item): float => (float)$item['total_usd'], $sales)),
        'sales_count' => count($sales),
        'suppliers_count' => count($data['suppliers']),
        'most_frequent_supplier_name' => $mostFrequentSupplier['name'] ?? null,
        'most_frequent_supplier_purchase_count' => $mostFrequentSupplier['count'] ?? 0,
        'clients_count' => count($data['clients']),
        'clients_with_fiados_count' => count($clientsWithOpenFiados),
        'latest' => array_slice($latest, 0, 5),
    ];
}

function dashboardData(PDO $pdo): array
{
    $suppliers = $pdo->query('SELECT rif AS id, name, rif FROM suppliers ORDER BY name')->fetchAll();
    $clients = $pdo->query('SELECT nickname AS id, nickname FROM clients ORDER BY nickname')->fetchAll();
    $categories = $pdo->query('SELECT name AS id, name FROM categories ORDER BY name')->fetchAll();
    $brands = $pdo->query(<<<'SQL'
        SELECT b.name AS id, b.name, COUNT(p.name) AS product_count
        FROM brands b
        LEFT JOIN products p ON p.brand_name = b.name
        GROUP BY b.name
        ORDER BY b.name
        SQL)->fetchAll();
    $products = $pdo->query(<<<'SQL'
        SELECT p.name AS id, p.name AS product_key, p.code, p.name, p.brand_name, p.presentation, p.aliases, p.fiado_price_usd, p.sale_price_usd, p.unit AS stock_unit, p.allow_decimals,
               c.name AS category, p.category_name AS category_id,
               p.initial_stock AS initial_stock,
               p.initial_stock + COALESCE(pt.quantity, 0) + COALESCE(prt.quantity, 0) - COALESCE(ft.quantity, 0) - COALESCE(wth.quantity, 0) - COALESCE(pin.quantity, 0) - COALESCE(fct.quantity, 0) - COALESCE(cwt.quantity, 0) - COALESCE(st.quantity, 0) - COALESCE(sct.quantity, 0) AS stock,
               COALESCE(pht.highest_unit_cost_usd, 0) AS highest_purchase_cost_usd,
               COALESCE((
                   SELECT (CASE WHEN recent_item.currency = 'BS' THEN recent_item.subtotal / NULLIF(recent_purchase.exchange_rate, 0) ELSE recent_item.subtotal END) /
                          NULLIF(recent_item.quantity, 0)
                   FROM purchase_products recent_item
                   JOIN purchases recent_purchase ON recent_purchase.id = recent_item.purchase_id
                   WHERE recent_item.product_name = p.name
                   ORDER BY recent_purchase.date DESC, recent_purchase.time DESC, recent_purchase.id DESC, recent_item.id DESC
                   LIMIT 1
               ), p.sale_price_usd) AS current_unit_cost_usd,
               (CASE WHEN lpi.currency = 'BS' THEN lpi.subtotal / NULLIF(lpp.exchange_rate, 0) ELSE lpi.subtotal END) / NULLIF(lpi.quantity, 0) AS lowest_purchase_cost_usd,
               lps.name AS lowest_purchase_supplier_name,
               lpi.currency AS lowest_purchase_currency,
               lpp.exchange_rate AS lowest_purchase_exchange_rate,
               lpc.combo_name AS lowest_purchase_combo_name,
               CASE WHEN pt.product_name IS NULL
                          AND prt.product_name IS NULL AND ft.product_name IS NULL AND wth.product_name IS NULL AND pin.product_name IS NULL AND pri.product_name IS NULL
                          AND NOT EXISTS (SELECT 1 FROM combo_products WHERE product_name = p.name)
                          AND NOT EXISTS (SELECT 1 FROM fiado_combo_products WHERE product_name = p.name)
                          AND NOT EXISTS (SELECT 1 FROM withdrawal_combo_products WHERE product_name = p.name)
                          AND NOT EXISTS (SELECT 1 FROM sale_products WHERE product_name = p.name)
                          AND NOT EXISTS (SELECT 1 FROM sale_combo_products WHERE product_name = p.name)
                    THEN 1 ELSE 0 END AS can_delete
        FROM products p
        LEFT JOIN categories c ON c.name = p.category_name
        LEFT JOIN (
            SELECT i.product_name, SUM(i.quantity) AS quantity
            FROM purchase_products i
            GROUP BY i.product_name
        ) pt ON pt.product_name = p.name
        LEFT JOIN (
            SELECT product_name, SUM(quantity) AS quantity
            FROM productions GROUP BY product_name
        ) prt ON prt.product_name = p.name
        LEFT JOIN (
            SELECT i.product_name,
                   MAX((CASE WHEN i.currency = 'BS' THEN i.subtotal / NULLIF(p.exchange_rate, 0) ELSE i.subtotal END) /
                       NULLIF(i.quantity, 0)) AS highest_unit_cost_usd
            FROM purchase_products i JOIN purchases p ON p.id = i.purchase_id
            GROUP BY i.product_name
        ) pht ON pht.product_name = p.name
        LEFT JOIN purchase_products lpi ON lpi.id = (
            SELECT candidate.id
            FROM purchase_products candidate
            JOIN purchases candidate_purchase ON candidate_purchase.id = candidate.purchase_id
            WHERE candidate.product_name = p.name
              AND candidate.quantity > 0
              AND (candidate.currency <> 'BS' OR candidate_purchase.exchange_rate > 0)
            ORDER BY (CASE WHEN candidate.currency = 'BS' THEN candidate.subtotal / NULLIF(candidate_purchase.exchange_rate, 0) ELSE candidate.subtotal END) / NULLIF(candidate.quantity, 0),
                     candidate_purchase.date DESC,
                     candidate_purchase.time DESC,
                     candidate_purchase.id DESC
            LIMIT 1
        )
        LEFT JOIN purchases lpp ON lpp.id = lpi.purchase_id
        LEFT JOIN suppliers lps ON lps.rif = lpp.supplier_rif
        LEFT JOIN purchase_combos lpc ON lpc.id = lpi.purchase_combo_id
        LEFT JOIN (
            SELECT product_name, SUM(quantity) AS quantity FROM fiado_products GROUP BY product_name
        ) ft ON ft.product_name = p.name
        LEFT JOIN (
            SELECT product_name, SUM(quantity) AS quantity FROM withdrawal_products GROUP BY product_name
        ) wth ON wth.product_name = p.name
        LEFT JOIN (
            SELECT product_name, SUM(quantity) AS quantity FROM production_inputs GROUP BY product_name
        ) pin ON pin.product_name = p.name
        LEFT JOIN (
            SELECT snapshot.product_name, SUM(item.quantity * snapshot.quantity) AS quantity
            FROM fiado_combo_products snapshot
            JOIN fiado_combos item ON item.id = snapshot.fiado_combo_item_id
            GROUP BY snapshot.product_name
        ) fct ON fct.product_name = p.name
        LEFT JOIN (
            SELECT snapshot.product_name, SUM(item.quantity * snapshot.quantity) AS quantity
            FROM withdrawal_combo_products snapshot
            JOIN withdrawal_combos item ON item.id = snapshot.withdrawal_combo_id
            GROUP BY snapshot.product_name
        ) cwt ON cwt.product_name = p.name
        LEFT JOIN (
            SELECT product_name, SUM(quantity) AS quantity
            FROM sale_products
            GROUP BY product_name
        ) st ON st.product_name = p.name
        LEFT JOIN (
            SELECT snapshot.product_name, SUM(item.quantity * snapshot.quantity) AS quantity
            FROM sale_combo_products snapshot
            JOIN sale_combos item ON item.id = snapshot.sale_combo_id
            GROUP BY snapshot.product_name
        ) sct ON sct.product_name = p.name
        LEFT JOIN (
            SELECT DISTINCT input_product_name AS product_name FROM recipe_inputs
        ) pri ON pri.product_name = p.name
        ORDER BY p.name
        SQL)->fetchAll();
    $productStockByName = [];
    foreach ($products as &$product) {
        $product['allow_decimals'] = (int)$product['allow_decimals'];
        $product['brand_name'] = (string)($product['brand_name'] ?? '');
        $product['presentation'] = (string)($product['presentation'] ?? '');
        $product['aliases'] = productAliasesFromStorage($product['aliases'] ?? null);
        $product['display_name'] = implode(' → ', array_values(array_filter([$product['brand_name'], $product['name'], $product['presentation']], static fn(string $part): bool => $part !== '')));
        $productStockByName[mb_strtolower((string)$product['product_key'])] = $product;
    }
    unset($product);
    $combos = $pdo->query('SELECT name AS id, name, sale_price_usd, fiado_price_usd, available_to_customers FROM combos ORDER BY name')->fetchAll();
    $comboPurchaseCosts = $pdo->query(<<<'SQL'
        SELECT pci.combo_name,
               (CASE WHEN pci.currency = 'BS' THEN pci.subtotal / NULLIF(p.exchange_rate, 0) ELSE pci.subtotal END) / NULLIF(pci.quantity, 0) AS unit_cost_usd,
               s.name AS supplier_name, pci.currency, p.exchange_rate,
               p.date, p.time, p.id
        FROM purchase_combos pci
        JOIN purchases p ON p.id = pci.purchase_id
        LEFT JOIN suppliers s ON s.rif = p.supplier_rif
        WHERE pci.quantity > 0 AND (pci.currency <> 'BS' OR p.exchange_rate > 0)
        ORDER BY pci.combo_name,
                 (CASE WHEN pci.currency = 'BS' THEN pci.subtotal / NULLIF(p.exchange_rate, 0) ELSE pci.subtotal END) / NULLIF(pci.quantity, 0),
                 p.date DESC, p.time DESC, p.id DESC
        SQL)->fetchAll();
    $lowestComboPurchaseByName = [];
    foreach ($comboPurchaseCosts as $purchaseCost) {
        $comboKey = mb_strtolower((string)$purchaseCost['combo_name']);
        if (isset($lowestComboPurchaseByName[$comboKey])) {
            continue;
        }
        $lowestComboPurchaseByName[$comboKey] = [
            'cost_usd' => (float)$purchaseCost['unit_cost_usd'],
            'supplier_name' => $purchaseCost['supplier_name'],
            'currency' => (string)$purchaseCost['currency'],
            'exchange_rate' => (float)$purchaseCost['exchange_rate'],
        ];
    }
    foreach ($combos as &$combo) {
        $combo['available_to_customers'] = (int)$combo['available_to_customers'];
        $lowestComboPurchase = $lowestComboPurchaseByName[mb_strtolower((string)$combo['name'])] ?? null;
        $combo['lowest_purchase_cost_usd'] = $lowestComboPurchase['cost_usd'] ?? null;
        $combo['lowest_purchase_supplier_name'] = $lowestComboPurchase['supplier_name'] ?? null;
        $combo['lowest_purchase_currency'] = $lowestComboPurchase['currency'] ?? null;
        $combo['lowest_purchase_exchange_rate'] = $lowestComboPurchase['exchange_rate'] ?? null;
    }
    unset($combo);
    $comboItemsQuery = $pdo->prepare(<<<'SQL'
        SELECT product_name, quantity
        FROM combo_products
        WHERE combo_name = ?
        ORDER BY product_name
        SQL);
    foreach ($combos as &$combo) {
        $comboItemsQuery->execute([$combo['name']]);
        $combo['items'] = [];
        $availability = null;
        $combo['estimated_cost_usd'] = 0.0;
        foreach ($comboItemsQuery->fetchAll() as $component) {
            $component['product_key'] = (string)$component['product_name'];
            $product = $productStockByName[mb_strtolower($component['product_key'])] ?? null;
            $component['product_name'] = (string)($product['name'] ?? $component['product_key']);
            $component['product_code'] = (string)($product['code'] ?? '');
            $component['product_display'] = (string)($product['display_name'] ?? $component['product_name']);
            $component['quantity'] = (float)$component['quantity'];
            $component['sale_price_usd'] = (float)($product['sale_price_usd'] ?? 0);
            $component['fiado_price_usd'] = (float)($product['fiado_price_usd'] ?? 0);
            $component['stock'] = (float)($product['stock'] ?? 0);
            $combo['estimated_cost_usd'] += $component['quantity'] * (float)($product['current_unit_cost_usd'] ?? $component['sale_price_usd']);
            $combo['items'][] = $component;
            $componentAvailability = (int)floor(max(0, $component['stock']) / $component['quantity'] + 0.0000001);
            $availability = $availability === null ? $componentAvailability : min($availability, $componentAvailability);
        }
        $combo['available'] = $availability ?? 0;
        $combo['sale_price_usd'] = (float)$combo['sale_price_usd'];
        $combo['fiado_price_usd'] = (float)$combo['fiado_price_usd'];
    }
    unset($combo);
    $users = $pdo->query('SELECT email, role_name, is_active FROM users ORDER BY email')->fetchAll();
    foreach ($users as &$user) {
        $user['is_active'] = (int)$user['is_active'];
    }
    unset($user);
    $roles = $pdo->query(<<<'SQL'
        SELECT r.name AS id, r.name, r.is_system, COUNT(u.email) AS user_count
        FROM roles r
        LEFT JOIN users u ON u.role_name = r.name
        GROUP BY r.name, r.is_system
        ORDER BY r.name
        SQL)->fetchAll();
    foreach ($roles as &$role) {
        $role['is_system'] = (int)$role['is_system'];
        $role['user_count'] = (int)$role['user_count'];
        $role['permissions'] = getRolePermissions($pdo, (string)$role['name']);
    }
    unset($role);

    $purchases = $pdo->query(<<<'SQL'
        SELECT p.id, p.supplier_rif AS supplier_id, s.name AS supplier_name, p.date AS purchase_date,
               p.time AS purchase_time, p.exchange_rate, p.customer_name, p.vat_usd
        FROM purchases p
        JOIN suppliers s ON s.rif = p.supplier_rif
        ORDER BY p.date DESC, p.time DESC, p.id DESC
        SQL)->fetchAll();
    $purchaseIndex = [];
    foreach ($purchases as $index => &$purchase) {
        $purchase['items'] = [];
        $purchase['payments'] = [];
        $purchase['net_usd'] = 0.0;
        $purchase['net_bs'] = 0.0;
        $purchase['total_usd'] = 0.0;
        $purchase['paid_usd'] = 0.0;
        $purchase['_has_usd_items'] = false;
        $purchase['_has_bs_items'] = false;
        $purchaseIndex[(string)$purchase['id']] = $index;
    }
    unset($purchase);

    $items = $pdo->query('SELECT i.id, i.purchase_id, i.product_name AS product_id, p.name AS description, p.name, p.code AS product_code, p.fiado_price_usd, p.sale_price_usd, i.quantity, i.subtotal, i.currency, i.purchase_combo_id FROM purchase_products i JOIN products p ON p.name = i.product_name ORDER BY i.id')->fetchAll();
    foreach ($items as $item) {
        if ($item['purchase_combo_id'] !== null) {
            continue;
        }
        $purchaseId = (string)$item['purchase_id'];
        if (!isset($purchaseIndex[$purchaseId])) {
            continue;
        }
        $purchase = &$purchases[$purchaseIndex[$purchaseId]];
        $rate = (float)$purchase['exchange_rate'];
        $subtotal = (float)$item['subtotal'];
        if ($item['currency'] === 'BS') {
            $purchase['_has_bs_items'] = true;
            $purchase['net_bs'] += $subtotal;
            $subtotalUsd = $rate > 0 ? $subtotal / $rate : 0;
        } else {
            $purchase['_has_usd_items'] = true;
            $purchase['net_bs'] += $rate > 0 ? $subtotal * $rate : 0;
            $subtotalUsd = $subtotal;
        }
        $item['unit_cost_usd'] = $item['quantity'] > 0 ? $subtotalUsd / (float)$item['quantity'] : 0;
        $item['item_type'] = 'product';
        $purchase['net_usd'] += $subtotalUsd;
        $purchase['items'][] = $item;
        unset($purchase);
    }
    $comboItems = $pdo->query(<<<'SQL'
        SELECT i.id, i.purchase_id, i.combo_name AS product_id, i.combo_name AS description,
               c.fiado_price_usd, c.sale_price_usd, i.quantity, i.subtotal, i.currency
        FROM purchase_combos i
        JOIN combos c ON c.name = i.combo_name
        ORDER BY i.id
        SQL)->fetchAll();
    foreach ($comboItems as $item) {
        $purchaseId = (string)$item['purchase_id'];
        if (!isset($purchaseIndex[$purchaseId])) {
            continue;
        }
        $purchase = &$purchases[$purchaseIndex[$purchaseId]];
        $rate = (float)$purchase['exchange_rate'];
        $subtotal = (float)$item['subtotal'];
        if ($item['currency'] === 'BS') {
            $purchase['_has_bs_items'] = true;
            $purchase['net_bs'] += $subtotal;
            $subtotalUsd = $rate > 0 ? $subtotal / $rate : 0;
        } else {
            $purchase['_has_usd_items'] = true;
            $purchase['net_bs'] += $rate > 0 ? $subtotal * $rate : 0;
            $subtotalUsd = $subtotal;
        }
        $item['unit_cost_usd'] = $item['quantity'] > 0 ? $subtotalUsd / (float)$item['quantity'] : 0;
        $item['item_type'] = 'combo';
        $purchase['net_usd'] += $subtotalUsd;
        $purchase['items'][] = $item;
        unset($purchase);
    }
    foreach ($pdo->query('SELECT * FROM purchase_payments ORDER BY paid_at DESC, id DESC')->fetchAll() as $payment) {
        $purchaseId = (string)$payment['purchase_id'];
        if (!isset($purchaseIndex[$purchaseId])) {
            continue;
        }
        $payment['amount_usd'] = $payment['currency'] === 'BS'
            ? (float)$payment['amount'] / (float)$payment['exchange_rate']
            : (float)$payment['amount'];
        $purchases[$purchaseIndex[$purchaseId]]['paid_usd'] += $payment['amount_usd'];
        $purchases[$purchaseIndex[$purchaseId]]['payments'][] = $payment;
    }
    foreach ($purchases as &$purchase) {
        $rate = (float)$purchase['exchange_rate'];
        $purchase['vat_usd'] = (float)$purchase['vat_usd'];
        $purchase['vat_bs'] = $rate > 0 ? round($purchase['vat_usd'] * $rate, 2) : 0.0;
        $purchase['total_usd'] = round($purchase['net_usd'], 2);
        $purchase['total_bs'] = round($purchase['net_bs'], 2);
        if ($rate <= 0 && $purchase['_has_bs_items']) {
            $purchase['net_usd'] = null;
            $purchase['total_usd'] = null;
            $purchase['balance_usd'] = null;
        } else {
            $purchase['net_usd'] = round($purchase['net_usd'] - $purchase['vat_usd'], 2);
            $purchase['balance_usd'] = round($purchase['total_usd'] - $purchase['paid_usd'], 2);
        }
        if ($rate <= 0 && $purchase['_has_usd_items']) {
            $purchase['net_bs'] = null;
            $purchase['total_bs'] = null;
        } else {
            $purchase['net_bs'] = round($purchase['net_bs'] - $purchase['vat_bs'], 2);
        }
        $purchase['paid_usd'] = round($purchase['paid_usd'], 2);
        unset($purchase['_has_usd_items'], $purchase['_has_bs_items']);
    }
    unset($purchase);

    $productions = $pdo->query(<<<'SQL'
        SELECT pr.id, pr.product_name AS product_id, p.code, p.name AS product_name, p.name AS product_key, p.brand_name, p.presentation, p.sale_price_usd, p.fiado_price_usd,
               pr.date AS production_date, pr.quantity
        FROM productions pr JOIN products p ON p.name = pr.product_name
        ORDER BY pr.date DESC, pr.id DESC
        SQL)->fetchAll();
    $productionIndex = [];
    foreach ($productions as $index => &$production) {
        $production['inputs'] = [];
        $production['product_display'] = implode(' → ', array_values(array_filter([(string)($production['brand_name'] ?? ''), (string)$production['product_name'], (string)$production['presentation']], static fn(string $part): bool => $part !== '')));
        $productionIndex[(int)$production['id']] = $index;
    }
    unset($production);
    $productsByName = [];
    foreach ($products as $product) {
        $productsByName[strtolower((string)$product['product_key'])] = $product;
    }
    foreach ($pdo->query('SELECT production_id, product_name, quantity, unit_cost_usd FROM production_inputs ORDER BY product_name')->fetchAll() as $input) {
        $productionId = (int)$input['production_id'];
        if (!isset($productionIndex[$productionId])) {
            continue;
        }
        $input['quantity'] = (float)$input['quantity'];
        $input['unit_cost_usd'] = (float)$input['unit_cost_usd'];
        $product = $productsByName[strtolower((string)$input['product_name'])] ?? null;
        $input['product_id'] = (string)$input['product_name'];
        $input['product_name'] = $input['product_id'];
        $input['product_display'] = (string)($product['display_name'] ?? $input['product_id']);
        $input['estimated_cost_usd'] = $input['quantity'] * $input['unit_cost_usd'];
        $productions[$productionIndex[$productionId]]['inputs'][] = $input;
    }
    foreach ($productions as &$production) {
        $production['total_cost_usd'] = array_sum(array_column($production['inputs'], 'estimated_cost_usd'));
        $production['total_cost_bs'] = null;
        $production['unit_cost_usd'] = (float)$production['quantity'] > 0
            ? $production['total_cost_usd'] / (float)$production['quantity']
            : 0.0;
    }
    unset($production);
    $productionRecipes = $pdo->query(<<<'SQL'
        SELECT r.product_name AS id, r.product_name AS product_id, p.name AS product_key, p.code, p.name AS product_name,
               p.brand_name, p.presentation
        FROM recipes r JOIN products p ON p.name = r.product_name
        ORDER BY p.name, p.brand_name, p.presentation
        SQL)->fetchAll();
    foreach ($productionRecipes as &$recipe) {
        $recipe['product_display'] = implode(' → ', array_values(array_filter([(string)($recipe['brand_name'] ?? ''), (string)$recipe['product_name'], (string)$recipe['presentation']], static fn(string $part): bool => $part !== '')));
        $stmt = $pdo->prepare('SELECT input_product_name AS product_name, quantity FROM recipe_inputs WHERE recipe_product_name = ? ORDER BY input_product_name');
        $stmt->execute([$recipe['product_name']]);
        $recipe['inputs'] = $stmt->fetchAll();
        foreach ($recipe['inputs'] as &$input) {
            $input['quantity'] = (float)$input['quantity'];
            $inputProduct = $productsByName[strtolower((string)$input['product_name'])] ?? null;
            $input['product_id'] = (string)$input['product_name'];
            $input['product_name'] = $input['product_id'];
            $input['product_display'] = (string)($inputProduct['display_name'] ?? $input['product_id']);
        }
        unset($input);
        $product = $productsByName[strtolower((string)$recipe['product_id'])] ?? null;
        $recipe['sale_price_usd'] = (float)($product['sale_price_usd'] ?? 0);
        $recipe['fiado_price_usd'] = (float)($product['fiado_price_usd'] ?? 0);
    }
    unset($recipe);

    $fiados = $pdo->query(<<<'SQL'
        SELECT f.id, f.client_nickname AS client_id, c.nickname AS client_name, f.date AS fiado_date
        FROM fiados f JOIN clients c ON c.nickname = f.client_nickname
        ORDER BY f.date DESC, f.id DESC
        SQL)->fetchAll();
    $fiadoIndex = [];
    foreach ($fiados as $index => &$fiado) {
        $fiado['items'] = [];
        $fiado['payments'] = [];
        $fiado['total_usd'] = 0.0;
        $fiado['paid_usd'] = 0.0;
        $fiadoIndex[(int)$fiado['id']] = $index;
    }
    unset($fiado);
    foreach ($pdo->query('SELECT i.id, i.fiado_id, i.product_name AS product_id, p.name AS description, p.code AS product_code, p.brand_name, p.presentation, i.quantity, i.product_fiado_price_usd AS unit_price_usd FROM fiado_products i JOIN products p ON p.name = i.product_name ORDER BY i.id')->fetchAll() as $item) {
        $item['product_display'] = implode(' → ', array_values(array_filter([(string)($item['brand_name'] ?? ''), (string)$item['description'], (string)$item['presentation']], static fn(string $part): bool => $part !== '')));
        $fiadoId = (int)$item['fiado_id'];
        if (!isset($fiadoIndex[$fiadoId])) {
            continue;
        }
        $item['subtotal_usd'] = (float)$item['quantity'] * (float)$item['unit_price_usd'];
        $fiados[$fiadoIndex[$fiadoId]]['total_usd'] += $item['subtotal_usd'];
        $fiados[$fiadoIndex[$fiadoId]]['items'][] = $item;
    }
    foreach ($pdo->query('SELECT id, fiado_id, combo_name AS product_id, combo_name AS description, quantity, combo_fiado_price_usd AS unit_price_usd FROM fiado_combos ORDER BY id')->fetchAll() as $item) {
        $fiadoId = (int)$item['fiado_id'];
        if (!isset($fiadoIndex[$fiadoId])) {
            continue;
        }
        $item['item_type'] = 'combo';
        $item['quantity'] = (float)$item['quantity'];
        $item['unit_price_usd'] = (float)$item['unit_price_usd'];
        $item['subtotal_usd'] = $item['quantity'] * $item['unit_price_usd'];
        $fiados[$fiadoIndex[$fiadoId]]['total_usd'] += $item['subtotal_usd'];
        $fiados[$fiadoIndex[$fiadoId]]['items'][] = $item;
    }
    foreach ($pdo->query('SELECT * FROM fiado_payments ORDER BY paid_at DESC, id DESC')->fetchAll() as $payment) {
        $fiadoId = (int)$payment['fiado_id'];
        if (!isset($fiadoIndex[$fiadoId])) {
            continue;
        }
        $payment['amount_usd'] = $payment['currency'] === 'BS'
            ? (float)$payment['amount'] / (float)$payment['exchange_rate']
            : (float)$payment['amount'];
        $fiados[$fiadoIndex[$fiadoId]]['paid_usd'] += $payment['amount_usd'];
        $fiados[$fiadoIndex[$fiadoId]]['payments'][] = $payment;
    }
    foreach ($fiados as &$fiado) {
        $fiado['total_usd'] = round($fiado['total_usd'], 2);
        $fiado['paid_usd'] = round($fiado['paid_usd'], 2);
        $fiado['balance_usd'] = round($fiado['total_usd'] - $fiado['paid_usd'], 2);
    }
    unset($fiado);

    $withdrawals = $pdo->query(<<<'SQL'
        SELECT withdrawal.id, item.product_name, withdrawal.date AS withdrawal_date,
               item.quantity, item.sale_price_usd, withdrawal.reason, 'product' AS item_type
        FROM withdrawals withdrawal
        JOIN withdrawal_products item ON item.withdrawal_id = withdrawal.id
        UNION ALL
        SELECT withdrawal.id, item.combo_name AS product_name, withdrawal.date AS withdrawal_date,
               item.quantity, item.sale_price_usd, withdrawal.reason, 'combo' AS item_type
        FROM withdrawals withdrawal
        JOIN withdrawal_combos item ON item.withdrawal_id = withdrawal.id
        ORDER BY 3 DESC, 1 DESC
        SQL)->fetchAll();
    foreach ($withdrawals as &$withdrawal) {
        $withdrawal['quantity'] = (float)$withdrawal['quantity'];
        $salePrice = $withdrawal['sale_price_usd'] === null ? null : (float)$withdrawal['sale_price_usd'];
        $withdrawal['sale_price_usd'] = $salePrice;
        $withdrawal['withdrawal_value_usd'] = $salePrice === null
            ? 0.0
            : round($withdrawal['quantity'] * $salePrice, 2);
        $withdrawal['value_complete'] = $salePrice === null ? 0 : 1;
    }
    unset($withdrawal);

    $sales = $pdo->query(<<<'SQL'
        SELECT s.id, s.client_nickname AS client_id, c.nickname AS client_name, s.date AS sale_date
        FROM sales s LEFT JOIN clients c ON c.nickname = s.client_nickname
        ORDER BY s.date DESC, s.id DESC
        SQL)->fetchAll();
    $saleIndex = [];
    foreach ($sales as $index => &$sale) {
        $sale['items'] = [];
        $sale['payments'] = [];
        $sale['total_usd'] = 0.0;
        $sale['paid_usd'] = 0.0;
        $saleIndex[(int)$sale['id']] = $index;
    }
    unset($sale);
    $saleComponents = [];
    foreach ($pdo->query('SELECT sale_combo_id, product_name, quantity FROM sale_combo_products ORDER BY product_name')->fetchAll() as $component) {
        $component['quantity'] = (float)$component['quantity'];
        $componentProduct = $productStockByName[mb_strtolower((string)$component['product_name'])] ?? null;
        $component['product_key'] = (string)$component['product_name'];
        $component['product_name'] = (string)($componentProduct['name'] ?? $component['product_key']);
        $component['product_display'] = (string)($componentProduct['display_name'] ?? $component['product_name']);
        $saleComponents[(int)$component['sale_combo_id']][] = $component;
    }
    foreach ($pdo->query(<<<'SQL'
        SELECT id, sale_id, 'product' AS item_type, product_name AS product_id,
               quantity, unit_price_usd
        FROM sale_products
        UNION ALL
        SELECT id, sale_id, 'combo' AS item_type, combo_name AS product_id,
               quantity, unit_price_usd
        FROM sale_combos
        ORDER BY id
        SQL)->fetchAll() as $item) {
        $saleId = (int)$item['sale_id'];
        if (!isset($saleIndex[$saleId])) {
            continue;
        }
        $item['id'] = (int)$item['id'];
        $item['quantity'] = (float)$item['quantity'];
        $item['unit_price_usd'] = (float)$item['unit_price_usd'];
        $product = $item['item_type'] === 'product' ? ($productStockByName[mb_strtolower((string)$item['product_id'])] ?? null) : null;
        $item['product_code'] = (string)($product['code'] ?? '');
        $item['description'] = $item['item_type'] === 'product'
            ? (string)($product['display_name'] ?? $item['product_id'])
            : (string)$item['product_id'];
        $item['subtotal_usd'] = $item['quantity'] * $item['unit_price_usd'];
        $item['components'] = $item['item_type'] === 'combo' ? ($saleComponents[$item['id']] ?? []) : [];
        $sales[$saleIndex[$saleId]]['total_usd'] += $item['subtotal_usd'];
        $sales[$saleIndex[$saleId]]['items'][] = $item;
    }
    foreach ($pdo->query('SELECT * FROM sale_payments ORDER BY paid_at DESC, id DESC')->fetchAll() as $payment) {
        $saleId = (int)$payment['sale_id'];
        if (!isset($saleIndex[$saleId])) {
            continue;
        }
        $payment['amount_usd'] = $payment['currency'] === 'BS'
            ? (float)$payment['amount'] / (float)$payment['exchange_rate']
            : (float)$payment['amount'];
        $sales[$saleIndex[$saleId]]['paid_usd'] += $payment['amount_usd'];
        $sales[$saleIndex[$saleId]]['payments'][] = $payment;
    }
    foreach ($sales as &$sale) {
        $sale['item_count'] = count($sale['items']);
        $sale['total_usd'] = round((float)$sale['total_usd'], 2);
        $sale['paid_usd'] = round((float)$sale['paid_usd'], 2);
        $sale['balance_usd'] = round($sale['total_usd'] - $sale['paid_usd'], 2);
    }
    unset($sale);

    $data = compact('suppliers', 'clients', 'categories', 'brands', 'products', 'combos', 'users', 'roles', 'purchases', 'sales', 'fiados', 'productions', 'productionRecipes', 'withdrawals');
    $data['dashboard'] = dashboardOverview($data);
    return $data;
}

function productStockMovements(PDO $pdo, string $productName): array
{
    $productQuery = $pdo->prepare(<<<'SQL'
        SELECT p.name, p.brand_name, p.presentation, p.unit,
               p.initial_stock AS initial_stock
        FROM products p
        WHERE p.name = ?
        SQL);
    $productQuery->execute([$productName]);
    $product = $productQuery->fetch();
    if (!$product) {
        throw new ApiException('El producto seleccionado ya no existe.', 404);
    }

    $stmt = $pdo->prepare(<<<'SQL'
        SELECT movement_date AS date, movement_time AS time, movement_type AS type,
               record_reference, context, reason, counterparty, quantity, sort_id
        FROM (
            SELECT purchase.date AS movement_date, purchase.time AS movement_time,
                   'purchase' AS movement_type, purchase.id AS record_reference, NULL AS context,
                   NULL AS reason, COALESCE(NULLIF(supplier.name, ''), 'Proveedor no disponible') AS counterparty,
                   item.quantity, item.id AS sort_id
            FROM purchase_products item
            JOIN purchases purchase ON purchase.id = item.purchase_id
            LEFT JOIN suppliers supplier ON supplier.rif = purchase.supplier_rif
            WHERE item.product_name = ?
            UNION ALL
            SELECT production.date, '', 'production', production.id, NULL, NULL, NULL,
                   production.quantity, production.id
            FROM productions production
            WHERE production.product_name = ?
            UNION ALL
            SELECT production.date, '', 'production_input', production.id, NULL, NULL, NULL,
                   input.quantity, input.production_id
            FROM production_inputs input
            JOIN productions production ON production.id = input.production_id
            WHERE input.product_name = ?
            UNION ALL
            SELECT fiado.date, '', 'fiado', fiado.id, NULL, NULL,
                   COALESCE(NULLIF(client.nickname, ''), 'Cliente no disponible'), item.quantity, item.id
            FROM fiado_products item
            JOIN fiados fiado ON fiado.id = item.fiado_id
            LEFT JOIN clients client ON client.nickname = fiado.client_nickname
            WHERE item.product_name = ?
            UNION ALL
            SELECT fiado.date, '', 'fiado_combo', fiado.id, item.combo_name, NULL,
                   COALESCE(NULLIF(client.nickname, ''), 'Cliente no disponible'),
                   snapshot.quantity * item.quantity, item.id
            FROM fiado_combo_products snapshot
            JOIN fiado_combos item ON item.id = snapshot.fiado_combo_item_id
            JOIN fiados fiado ON fiado.id = item.fiado_id
            LEFT JOIN clients client ON client.nickname = fiado.client_nickname
            WHERE snapshot.product_name = ?
            UNION ALL
            SELECT withdrawal.date, '', 'withdrawal', withdrawal.id, NULL, withdrawal.reason, NULL,
                   item.quantity, withdrawal.id
            FROM withdrawal_products item
            JOIN withdrawals withdrawal ON withdrawal.id = item.withdrawal_id
            WHERE item.product_name = ?
            UNION ALL
            SELECT withdrawal.date, '', 'withdrawal_combo', withdrawal.id, item.combo_name,
                   withdrawal.reason, NULL, snapshot.quantity * item.quantity, withdrawal.id
            FROM withdrawal_combo_products snapshot
            JOIN withdrawal_combos item ON item.id = snapshot.withdrawal_combo_id
            JOIN withdrawals withdrawal ON withdrawal.id = item.withdrawal_id
            WHERE snapshot.product_name = ?
            UNION ALL
            SELECT sale.date, '', 'sale', sale.id, NULL, NULL, NULL,
                   item.quantity, item.id
            FROM sale_products item
            JOIN sales sale ON sale.id = item.sale_id
            WHERE item.product_name = ?
            UNION ALL
            SELECT sale.date, '', 'sale_combo', sale.id, item.combo_name, NULL, NULL,
                   snapshot.quantity * item.quantity, item.id
            FROM sale_combo_products snapshot
            JOIN sale_combos item ON item.id = snapshot.sale_combo_id
            JOIN sales sale ON sale.id = item.sale_id
            WHERE snapshot.product_name = ?
        ) movements
        ORDER BY movement_date, movement_time, sort_id, movement_type
        SQL);
    $stmt->execute(array_fill(0, 9, $productName));

    $initialStock = (float)$product['initial_stock'];
    $balance = $initialStock;
    $movements = [[
        'type' => 'opening',
        'date' => null,
        'label' => 'Cantidad inicial registrada',
        'quantity' => $initialStock,
        'balance_after' => $balance,
    ]];
    $reasonLabels = ['personal' => 'Consumo', 'gift' => 'Regalo', 'lost' => 'Extravío', 'damaged' => 'Dañado'];

    foreach ($stmt->fetchAll() as $row) {
        $type = (string)$row['type'];
        $reference = (string)$row['record_reference'];
        $context = (string)($row['context'] ?? '');
        $counterparty = (string)($row['counterparty'] ?? '');
        $isDecrease = in_array($type, ['production_input', 'fiado', 'fiado_combo', 'withdrawal', 'withdrawal_combo', 'sale', 'sale_combo'], true);
        $quantity = abs((float)$row['quantity']) * ($isDecrease ? -1 : 1);
        $reason = $reasonLabels[(string)($row['reason'] ?? '')] ?? 'Retiro';
        $label = match ($type) {
            'purchase' => "Compra a {$counterparty}",
            'production' => "Producción #{$reference}",
            'production_input' => "Insumo de producción #{$reference}",
            'fiado' => "Fiado de {$counterparty}",
            'fiado_combo' => "Fiado de combo «{$context}» para {$counterparty}",
            'withdrawal' => "Retiro por {$reason} #{$reference}",
            'withdrawal_combo' => "Retiro de combo «{$context}» por {$reason} #{$reference}",
            'sale' => "Venta #{$reference}",
            'sale_combo' => "Venta de combo «{$context}» #{$reference}",
            default => 'Movimiento de inventario',
        };
        $balance += $quantity;
        $movements[] = [
            'type' => $type,
            'date' => (string)$row['date'],
            'label' => $label,
            'quantity' => $quantity,
            'balance_after' => $balance,
        ];
    }

    $displayName = implode(' → ', array_values(array_filter(
        [(string)($product['brand_name'] ?? ''), (string)$product['name'], (string)$product['presentation']],
        static fn(string $part): bool => $part !== ''
    )));

    return [
        'product' => [
            'name' => $displayName,
            'unit' => (string)$product['unit'],
        ],
        'initial_stock' => $initialStock,
        'stock' => availableProductStock($pdo, $productName),
        'movements' => $movements,
    ];
}

function availableProductStock(PDO $pdo, string $productName): float
{
    $stmt = $pdo->prepare(<<<'SQL'
        SELECT COALESCE((SELECT initial_stock FROM products WHERE name = ?), 0) +
               COALESCE((SELECT SUM(quantity) FROM purchase_products WHERE product_name = ?), 0) +
               COALESCE((SELECT SUM(quantity) FROM productions WHERE product_name = ?), 0) -
               COALESCE((SELECT SUM(quantity) FROM fiado_products WHERE product_name = ?), 0) -
               COALESCE((SELECT SUM(quantity) FROM withdrawal_products WHERE product_name = ?), 0) -
               COALESCE((SELECT SUM(quantity) FROM production_inputs WHERE product_name = ?), 0) -
               COALESCE((SELECT SUM(snapshot.quantity * item.quantity) FROM fiado_combo_products snapshot JOIN fiado_combos item ON item.id = snapshot.fiado_combo_item_id WHERE snapshot.product_name = ?), 0) -
               COALESCE((SELECT SUM(snapshot.quantity * item.quantity) FROM withdrawal_combo_products snapshot JOIN withdrawal_combos item ON item.id = snapshot.withdrawal_combo_id WHERE snapshot.product_name = ?), 0) -
               COALESCE((SELECT SUM(quantity) FROM sale_products WHERE product_name = ?), 0) -
               COALESCE((SELECT SUM(snapshot.quantity * item.quantity) FROM sale_combo_products snapshot JOIN sale_combos item ON item.id = snapshot.sale_combo_id WHERE snapshot.product_name = ?), 0)
        SQL);
    $stmt->execute([$productName, $productName, $productName, $productName, $productName, $productName, $productName, $productName, $productName, $productName]);
    return (float)$stmt->fetchColumn();
}

function comboComponents(PDO $pdo, string $comboName): array
{
    $stmt = $pdo->prepare('SELECT product_name, quantity FROM combo_products WHERE combo_name = ? ORDER BY product_name');
    $stmt->execute([$comboName]);
    return $stmt->fetchAll();
}

function availableComboStock(PDO $pdo, string $comboName): int
{
    $components = comboComponents($pdo, $comboName);
    if (!$components) {
        return 0;
    }
    $available = null;
    foreach ($components as $component) {
        $required = (float)$component['quantity'];
        if ($required <= 0) {
            return 0;
        }
        $count = (int)floor(max(0, availableProductStock($pdo, (string)$component['product_name'])) / $required + 0.0000001);
        $available = $available === null ? $count : min($available, $count);
    }
    return $available ?? 0;
}

function comboAvailableToCustomers(PDO $pdo, string $comboName): bool
{
    $stmt = $pdo->prepare('SELECT available_to_customers FROM combos WHERE name = ?');
    $stmt->execute([$comboName]);
    $available = $stmt->fetchColumn();
    return $available !== false && (int)$available === 1;
}

function updateOpenFiadoProductPrices(PDO $pdo, string $productName, float $price): void
{
    $fiados = $pdo->query(<<<'SQL'
        SELECT f.id,
               COALESCE((SELECT SUM(i.quantity * i.product_fiado_price_usd) FROM fiado_products i WHERE i.fiado_id = f.id), 0) +
               COALESCE((SELECT SUM(i.quantity * i.combo_fiado_price_usd) FROM fiado_combos i WHERE i.fiado_id = f.id), 0) AS total_usd,
               COALESCE((SELECT SUM(CASE WHEN p.currency = 'BS' THEN p.amount / NULLIF(p.exchange_rate, 0) ELSE p.amount END)
                         FROM fiado_payments p WHERE p.fiado_id = f.id), 0) AS paid_usd
        FROM fiados f
        SQL)->fetchAll();
    $update = $pdo->prepare('UPDATE fiado_products SET product_fiado_price_usd = ? WHERE fiado_id = ? AND product_name = ?');

    foreach ($fiados as $fiado) {
        $total = round((float)$fiado['total_usd'], 2);
        $paid = round((float)$fiado['paid_usd'], 2);
        if (round($total - $paid, 2) > 0.005) {
            $update->execute([$price, (int)$fiado['id'], $productName]);
        }
    }
}

function updateOpenFiadoComboPrices(PDO $pdo, string $comboName, float $price): void
{
    $fiados = $pdo->query(<<<'SQL'
        SELECT f.id,
               COALESCE((SELECT SUM(i.quantity * i.product_fiado_price_usd) FROM fiado_products i WHERE i.fiado_id = f.id), 0) +
               COALESCE((SELECT SUM(i.quantity * i.combo_fiado_price_usd) FROM fiado_combos i WHERE i.fiado_id = f.id), 0) AS total_usd,
               COALESCE((SELECT SUM(CASE WHEN p.currency = 'BS' THEN p.amount / NULLIF(p.exchange_rate, 0) ELSE p.amount END)
                         FROM fiado_payments p WHERE p.fiado_id = f.id), 0) AS paid_usd
        FROM fiados f
        SQL)->fetchAll();
    $update = $pdo->prepare('UPDATE fiado_combos SET combo_fiado_price_usd = ? WHERE fiado_id = ? AND combo_name = ?');

    foreach ($fiados as $fiado) {
        if (round((float)$fiado['total_usd'] - (float)$fiado['paid_usd'], 2) > 0.005) {
            $update->execute([$price, (int)$fiado['id'], $comboName]);
        }
    }
}

function updateProductSalePrice(PDO $pdo, string $productName, float $price): void
{
    $current = $pdo->prepare('SELECT sale_price_usd FROM products WHERE name = ?');
    $current->execute([$productName]);
    $currentPrice = $current->fetchColumn();
    if ($currentPrice === false) {
        throw new ApiException('El producto ya no existe.', 404);
    }
    if ((float)$currentPrice === $price) {
        return;
    }

    $pdo->prepare('UPDATE products SET sale_price_usd = ? WHERE name = ?')->execute([$price, $productName]);
}

function updateProductFiadoPrice(PDO $pdo, string $productName, float $price): void
{
    $current = $pdo->prepare('SELECT fiado_price_usd FROM products WHERE name = ?');
    $current->execute([$productName]);
    $currentPrice = $current->fetchColumn();
    if ($currentPrice === false) {
        throw new ApiException('El producto ya no existe.', 404);
    }
    if ((float)$currentPrice === $price) {
        return;
    }

    $pdo->prepare('UPDATE products SET fiado_price_usd = ? WHERE name = ?')->execute([$price, $productName]);
    updateOpenFiadoProductPrices($pdo, $productName, $price);
}

function updateProductPrices(PDO $pdo, string $productName, float $salePrice, float $fiadoPrice): void
{
    updateProductSalePrice($pdo, $productName, $salePrice);
    updateProductFiadoPrice($pdo, $productName, $fiadoPrice);
}

function storeProductionRecipe(PDO $pdo, string $productName, array $inputs): void
{
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $pdo->prepare('INSERT IGNORE INTO recipes(product_name) VALUES (?)')->execute([$productName]);
    } else {
        $pdo->prepare('INSERT OR IGNORE INTO recipes(product_name) VALUES (?)')->execute([$productName]);
    }
    $pdo->prepare('DELETE FROM recipe_inputs WHERE recipe_product_name = ?')->execute([$productName]);
    $insert = $pdo->prepare('INSERT INTO recipe_inputs(recipe_product_name, input_product_name, quantity) VALUES (?, ?, ?)');
    foreach ($inputs as $input) {
        $insert->execute([$productName, $input['product_name'], $input['quantity']]);
    }
}

function saveRecipe(PDO $pdo, array $data): string
{
    $productName = text($data, 'product_name', 180);
    $product = $pdo->prepare('SELECT name FROM products WHERE name = ?');
    $product->execute([$productName]);
    $productName = $product->fetchColumn();
    if ($productName === false) {
        throw new ApiException('Selecciona un producto existente para asociarlo a la receta.');
    }

    $rows = $data['inputs'] ?? [];
    if (!is_array($rows) || count($rows) < 1 || count($rows) > 100) {
        throw new ApiException('Agrega al menos un insumo a la receta.');
    }
    $normalized = [];
    $lookup = $pdo->prepare('SELECT name FROM products WHERE name = ?');
    foreach ($rows as $row) {
        if (!is_array($row)) {
            throw new ApiException('Hay un insumo inválido en la receta.');
        }
        $name = trim((string)($row['product_name'] ?? ''));
        $quantityInput = trim((string)($row['quantity'] ?? ''));
        if ($name === '' && $quantityInput === '') {
            continue;
        }
        if ($name === '' || strcasecmp($name, (string)$productName) === 0) {
            throw new ApiException('Cada insumo debe ser un producto distinto al producto elaborado.');
        }
        $lookup->execute([$name]);
        $canonical = $lookup->fetchColumn();
        if ($canonical === false) {
            throw new ApiException('Registra primero cada producto usado como insumo.');
        }
        $key = mb_strtolower((string)$canonical);
        $quantity = numberValue(['quantity' => decimalInput($quantityInput)], 'quantity', 0.000001);
        validateProductQuantity($pdo, (string)$canonical, $quantity);
        $normalized[$key] ??= ['product_name' => (string)$canonical, 'quantity' => 0.0];
        $normalized[$key]['quantity'] += $quantity;
    }
    if (!$normalized) {
        throw new ApiException('Agrega al menos un insumo a la receta.');
    }

    $pdo->beginTransaction();
    try {
        storeProductionRecipe($pdo, (string)$productName, array_values($normalized));
        $pdo->commit();
        return (string)$productName;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function saveCombo(PDO $pdo, array $data): string
{
    $originalName = text($data, 'original_name', 180, false);
    $name = text($data, 'name', 180);
    $customerAvailability = $data['available_to_customers'] ?? '1';
    if (!in_array($customerAvailability, [true, false, 1, 0, '1', '0', 'true', 'false', 'on', 'off'], true)) {
        throw new ApiException('Indica si el combo estará disponible para los clientes.');
    }
    $availableToCustomers = in_array($customerAvailability, [true, 1, '1', 'true', 'on'], true) ? 1 : 0;
    $salePrice = $availableToCustomers ? numberValue(['sale_price_usd' => decimalInput($data['sale_price_usd'] ?? null)], 'sale_price_usd', 0) : null;
    $fiadoPrice = $availableToCustomers ? numberValue(['fiado_price_usd' => decimalInput($data['fiado_price_usd'] ?? null)], 'fiado_price_usd', 0) : null;
    $rows = $data['items'] ?? [];
    if (!is_array($rows) || count($rows) < 1 || count($rows) > 100) {
        throw new ApiException('Agrega al menos un producto al combo.');
    }

    $productNameQuery = $pdo->prepare('SELECT name FROM products WHERE name = ?');
    $comboNameQuery = $pdo->prepare('SELECT name FROM combos WHERE name = ?');
    $normalized = [];
    $newProducts = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            throw new ApiException('Hay un producto inválido en el combo.');
        }
        $requestedName = trim((string)($row['product_name'] ?? ''));
        $quantityInput = trim((string)($row['quantity'] ?? ''));
        if ($requestedName === '' && $quantityInput === '') {
            continue;
        }
        if ($requestedName === '' || mb_strtolower($requestedName, 'UTF-8') === mb_strtolower($name, 'UTF-8')) {
            throw new ApiException('Escribe una descripción válida; un combo no puede incluirse a sí mismo.');
        }
        if (mb_strlen($requestedName, 'UTF-8') > 180) {
            throw new ApiException('La descripción de cada producto puede tener como máximo 180 caracteres.');
        }
        $comboNameQuery->execute([$requestedName]);
        if ($comboNameQuery->fetchColumn() !== false) {
            throw new ApiException('Un combo no puede incluir otros combos.');
        }
        $productCode = trim((string)($row['product_code'] ?? ''));
        $canonicalName = $productCode !== '' ? productNameByAlias($pdo, $productCode) : null;
        $canonicalName ??= productNameByAlias($pdo, $requestedName);
        $isNewProduct = false;
        if ($canonicalName === null) {
            $requestedNameKey = mb_strtolower($requestedName, 'UTF-8');
            foreach ($newProducts as $pendingProduct) {
                $pendingDisplayName = implode(' → ', array_filter([
                    $pendingProduct['brand_name'],
                    $pendingProduct['name'],
                    $pendingProduct['presentation'],
                ]));
                $pendingNames = array_merge([$pendingProduct['name'], $pendingDisplayName], $pendingProduct['aliases']);
                if (in_array($requestedNameKey, array_map(static fn(string $pendingName): string => mb_strtolower($pendingName, 'UTF-8'), $pendingNames), true)) {
                    $canonicalName = $pendingProduct['key'];
                    $isNewProduct = true;
                    break;
                }
            }
        }
        if ($canonicalName === null) {
            $productName = text($row, 'name', 180, false) ?: $requestedName;
            $productCode = trim((string)($row['product_code'] ?? ''));
            if ($productCode === '') {
                $productCode = generatedProductCode($pdo, $productName, array_column($newProducts, 'code'));
            } else {
                $productCode = text($row, 'product_code', 80);
            }
            $codeKey = mb_strtolower($productCode, 'UTF-8');
            $aliases = validateProductAliases($pdo, $productName, '', productAliasesFromInput([$requestedName], $productName), $productCode);
            if (isset($newProducts[$codeKey])) {
                $pendingProduct = $newProducts[$codeKey];
                if (mb_strtolower($pendingProduct['name'], 'UTF-8') !== mb_strtolower($productName, 'UTF-8')
                    || mb_strtolower((string)$pendingProduct['brand_name'], 'UTF-8') !== mb_strtolower(text($row, 'brand_name', 100, false), 'UTF-8')
                    || mb_strtolower($pendingProduct['presentation'], 'UTF-8') !== mb_strtolower(text($row, 'presentation', 80, false), 'UTF-8')) {
                    throw new ApiException('Ya existe un producto nuevo con ese código.');
                }
                $newProducts[$codeKey]['aliases'] = productAliasesFromInput(array_merge($pendingProduct['aliases'], $aliases), $productName);
            } else {
                $hasPendingName = array_filter($newProducts, static fn(array $pending): bool => mb_strtolower($pending['name'], 'UTF-8') === mb_strtolower($productName, 'UTF-8'));
                $canonicalName = $hasPendingName ? 'SKU:' . $productCode : productStorageKey($pdo, $productName, $productCode);
                $newProducts[$codeKey] = [
                    'code' => $productCode,
                    'key' => $canonicalName,
                    'name' => $productName,
                    'brand_name' => text($row, 'brand_name', 100, false),
                    'presentation' => text($row, 'presentation', 80, false),
                    'aliases' => $aliases,
                ];
            }
            $canonicalName = $newProducts[$codeKey]['key'];
            $isNewProduct = true;
        }
        $key = mb_strtolower($canonicalName, 'UTF-8');
        $quantity = numberValue(['quantity' => decimalInput($quantityInput)], 'quantity', 0.000001);
        if (!$isNewProduct) {
            validateProductQuantity($pdo, $canonicalName, $quantity);
        }
        $normalized[$key] ??= ['product_name' => $canonicalName, 'quantity' => 0.0];
        $normalized[$key]['quantity'] += $quantity;
    }
    if (!$normalized) {
        throw new ApiException('Agrega al menos un producto al combo.');
    }
    $productNameQuery->execute([$name]);
    if ($productNameQuery->fetchColumn() !== false) {
        throw new ApiException('El nombre del combo ya está usado por un producto. Usa un nombre distinto.');
    }
    $comboNameQuery->execute([$name]);
    $matchingCombo = $comboNameQuery->fetchColumn();
    if ($matchingCombo !== false && ($originalName === '' || strcasecmp((string)$matchingCombo, $originalName) !== 0)) {
        throw new ApiException('Ya existe un combo con ese nombre.');
    }

    $pdo->beginTransaction();
    try {
        $productInsert = $pdo->prepare('INSERT INTO products(code, name, fiado_price_usd, sale_price_usd, brand_name, presentation, aliases) VALUES (?, ?, 0, 0, ?, ?, ?)');
        foreach ($newProducts as $newProduct) {
            $brandName = registerProductBrand($pdo, $newProduct['brand_name']);
            $productInsert->execute([$newProduct['code'], $newProduct['key'], $brandName, $newProduct['presentation'], json_encode($newProduct['aliases'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
        }
        if ($originalName !== '') {
            $exists = $pdo->prepare('SELECT name, fiado_price_usd FROM combos WHERE name = ?');
            $exists->execute([$originalName]);
            $currentCombo = $exists->fetch(PDO::FETCH_ASSOC);
            if (!$currentCombo) {
                throw new ApiException('El combo ya no existe.', 404);
            }
            if ($availableToCustomers) {
                $pdo->prepare('UPDATE combos SET name = ?, sale_price_usd = ?, fiado_price_usd = ?, available_to_customers = ? WHERE name = ?')
                    ->execute([$name, $salePrice, $fiadoPrice, $availableToCustomers, $originalName]);
                if (abs((float)$currentCombo['fiado_price_usd'] - $fiadoPrice) > 0.0000001) {
                    updateOpenFiadoComboPrices($pdo, $name, $fiadoPrice);
                }
            } else {
                $pdo->prepare('UPDATE combos SET name = ?, available_to_customers = ? WHERE name = ?')
                    ->execute([$name, $availableToCustomers, $originalName]);
            }
        } else {
            if ($availableToCustomers) {
                $pdo->prepare('INSERT INTO combos(name, sale_price_usd, fiado_price_usd, available_to_customers) VALUES (?, ?, ?, ?)')
                    ->execute([$name, $salePrice, $fiadoPrice, $availableToCustomers]);
            } else {
                $pdo->prepare('INSERT INTO combos(name, available_to_customers) VALUES (?, ?)')
                    ->execute([$name, $availableToCustomers]);
            }
        }
        $pdo->prepare('DELETE FROM combo_products WHERE combo_name = ?')->execute([$name]);
        $insert = $pdo->prepare('INSERT INTO combo_products(combo_name, product_name, quantity) VALUES (?, ?, ?)');
        foreach ($normalized as $component) {
            $insert->execute([$name, $component['product_name'], $component['quantity']]);
        }
        $pdo->commit();
        return $name;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function latestProductUnitCostUsd(PDO $pdo, string $productName): float
{
    $stmt = $pdo->prepare(<<<'SQL'
        SELECT COALESCE((
            SELECT (CASE WHEN item.currency = 'BS' THEN item.subtotal / NULLIF(purchase_record.exchange_rate, 0) ELSE item.subtotal END) /
                   NULLIF(item.quantity, 0)
            FROM purchase_products item
            JOIN purchases purchase_record ON purchase_record.id = item.purchase_id
            WHERE item.product_name = input_product.name
            ORDER BY purchase_record.date DESC, purchase_record.time DESC, purchase_record.id DESC, item.id DESC
            LIMIT 1
        ), input_product.sale_price_usd)
        FROM products input_product
        WHERE input_product.name = ?
        SQL);
    $stmt->execute([$productName]);
    return (float)$stmt->fetchColumn();
}

function updateProductionInputUnitCosts(PDO $pdo, array $productNames): void
{
    $update = $pdo->prepare('UPDATE production_inputs SET unit_cost_usd = ? WHERE product_name = ?');
    foreach (array_unique($productNames) as $productName) {
        $productName = (string)$productName;
        if ($productName !== '') {
            $update->execute([latestProductUnitCostUsd($pdo, $productName), $productName]);
        }
    }
}

function saveCategory(PDO $pdo, array $data): string
{
    $originalName = text($data, 'original_name', 100, false);
    $name = text($data, 'name', 100);
    if ($originalName !== '') {
        $exists = $pdo->prepare('SELECT name FROM categories WHERE name = ?');
        $exists->execute([$originalName]);
        $current = $exists->fetchColumn();
        if ($current === false) {
            throw new ApiException('La categoría ya no existe.', 404);
        }
        $stmt = $pdo->prepare('UPDATE categories SET name = ? WHERE name = ?');
        $stmt->execute([$name, $originalName]);
    } else {
        $pdo->prepare('INSERT INTO categories(name) VALUES (?)')->execute([$name]);
    }
    return $name;
}

function currency(array $data, string $key = 'currency'): string
{
    $value = strtoupper(text($data, $key, 3));
    if (!in_array($value, ['USD', 'BS'], true)) {
        throw new ApiException('Selecciona una moneda válida.');
    }
    return $value;
}

function saveSupplier(PDO $pdo, array $data): string
{
    $originalRif = text($data, 'original_rif', 40, false);
    $name = text($data, 'name');
    $rif = text($data, 'rif', 40);

    if ($originalRif !== '') {
        $current = $pdo->prepare('SELECT rif FROM suppliers WHERE rif = ?');
        $current->execute([$originalRif]);
        if (!$current->fetch()) {
            throw new ApiException('El proveedor ya no existe.', 404);
        }
        $stmt = $pdo->prepare('UPDATE suppliers SET name = ?, rif = ? WHERE rif = ?');
        $stmt->execute([$name, $rif, $originalRif]);
        return $rif;
    }

    $stmt = $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)');
    $stmt->execute([$name, $rif]);
    return $rif;
}

function saveProductBrand(PDO $pdo, array $data): string
{
    $originalName = text($data, 'original_name', 100, false);
    $name = text($data, 'name', 100);
    $lookup = $pdo->prepare('SELECT name FROM brands WHERE name = ?');

    if ($originalName !== '') {
        $lookup->execute([$originalName]);
        $currentName = $lookup->fetchColumn();
        if ($currentName === false) {
            throw new ApiException('La marca ya no existe.', 404);
        }
        $lookup->execute([$name]);
        $matchingName = $lookup->fetchColumn();
        if ($matchingName !== false && mb_strtolower((string)$matchingName, 'UTF-8') !== mb_strtolower((string)$currentName, 'UTF-8')) {
            throw new ApiException('Ya existe una marca con ese nombre.');
        }

        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE brands SET name = ? WHERE name = ?')->execute([$name, $currentName]);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
        return $name;
    }

    $lookup->execute([$name]);
    if ($lookup->fetchColumn() !== false) {
        throw new ApiException('Ya existe una marca con ese nombre.');
    }
    $pdo->prepare('INSERT INTO brands(name) VALUES (?)')->execute([$name]);
    return $name;
}

function registerProductBrand(PDO $pdo, string $name): ?string
{
    if ($name === '') {
        return null;
    }
    $lookup = $pdo->prepare('SELECT name FROM brands WHERE name = ?');
    $lookup->execute([$name]);
    $existing = $lookup->fetchColumn();
    if ($existing !== false) {
        return (string)$existing;
    }
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $pdo->prepare('INSERT IGNORE INTO brands(name) VALUES (?)')->execute([$name]);
    } else {
        $pdo->prepare('INSERT OR IGNORE INTO brands(name) VALUES (?)')->execute([$name]);
    }
    $lookup->execute([$name]);
    $registered = $lookup->fetchColumn();
    if ($registered === false) {
        throw new ApiException('No se pudo registrar la marca del producto.');
    }
    return (string)$registered;
}

function saveProduct(PDO $pdo, array $data): string
{
    $originalName = text($data, 'original_name', 180, false);
    $name = $originalName !== '' ? $originalName : text($data, 'name', 180);
    $code = text($data, 'code', 80, false);
    if ($code === '' && $originalName !== '') {
        $existingCode = $pdo->prepare('SELECT code FROM products WHERE name = ?');
        $existingCode->execute([$originalName]);
        $code = (string)($existingCode->fetchColumn() ?: '');
    }
    if ($code === '') {
        $code = generatedProductCode($pdo, $name);
    }
    $brandName = text($data, 'brand_name', 100, false);
    $presentation = text($data, 'presentation', 80, false);
    $aliases = productAliasesFromInput($data['aliases'] ?? [], $name);
    $aliases = validateProductAliases($pdo, $name, $originalName, $aliases, $code);
    $salePrice = numberValue(['sale_price_usd' => decimalInput($data['sale_price_usd'] ?? null)], 'sale_price_usd', 0);
    $fiadoPrice = numberValue(['fiado_price_usd' => decimalInput($data['fiado_price_usd'] ?? null)], 'fiado_price_usd', 0);
    $unit = text($data, 'unit', 8, false) ?: 'unit';
    if (!in_array($unit, ['unit', 'kg', 'l'], true)) {
        throw new ApiException('Selecciona una unidad de medida válida.');
    }
    $allowDecimalsValue = $data['allow_decimals'] ?? '1';
    if (!in_array($allowDecimalsValue, [true, false, 1, 0, '1', '0', 'true', 'false', 'on', 'off'], true)) {
        throw new ApiException('Indica si el producto admite cantidades decimales.');
    }
    $allowDecimals = in_array($allowDecimalsValue, [true, 1, '1', 'true', 'on'], true) ? 1 : 0;
    $categoryName = text($data, 'category_name', 100, false);
    $comboNameCheck = $pdo->prepare('SELECT name FROM combos WHERE name = ?');
    $comboNameCheck->execute([$name]);
    if ($comboNameCheck->fetchColumn() !== false) {
        throw new ApiException('Ese nombre ya está asignado a un combo. Usa un nombre distinto para el producto.');
    }
    if ($categoryName !== '') {
        $category = $pdo->prepare('SELECT name FROM categories WHERE name = ?');
        $category->execute([$categoryName]);
        $existingCategory = $category->fetchColumn();
        if ($existingCategory === false) {
            $pdo->prepare('INSERT INTO categories(name) VALUES (?)')->execute([$categoryName]);
        } else {
            $categoryName = (string)$existingCategory;
        }
    } else {
        $categoryName = null;
    }
    $initialStock = optionalNumberValue(
        ['initial_stock' => decimalInput($data['initial_stock'] ?? null)],
        'initial_stock',
        0
    );
    if ($initialStock !== null && $allowDecimals === 0 && abs($initialStock - round($initialStock)) > 0.0000001) {
        throw new ApiException('Este producto solo admite cantidades iniciales enteras.');
    }

    if ($originalName !== '') {
        $exists = $pdo->prepare('SELECT name FROM products WHERE name = ?');
        $exists->execute([$originalName]);
        $current = $exists->fetch();
        if (!$current) {
            throw new ApiException('El producto ya no existe.', 404);
        }
        $pdo->beginTransaction();
        try {
            $brandName = registerProductBrand($pdo, $brandName);
            $stockBefore = availableProductStock($pdo, $originalName);
            $stmt = $pdo->prepare('UPDATE products SET code = ?, category_name = ?, unit = ?, allow_decimals = ?, brand_name = ?, presentation = ?, aliases = ? WHERE name = ?');
            $stmt->execute([$code, $categoryName, $unit, $allowDecimals, $brandName, $presentation, json_encode($aliases, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), $originalName]);
            updateProductPrices($pdo, $originalName, $salePrice, $fiadoPrice);
            if ($initialStock !== null) {
                $pdo->prepare('UPDATE products SET initial_stock = ? WHERE name = ?')->execute([$initialStock, $originalName]);
                $stockAfter = availableProductStock($pdo, $originalName);
                if ($stockAfter < -0.0000001 && $stockAfter < $stockBefore - 0.0000001) {
                    throw new ApiException('No puedes reducir la cantidad disponible inicial por debajo de lo consumido, fiado o retirado.');
                }
            }
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
        return $originalName;
    }

    $productKey = productStorageKey($pdo, $name, $code);
    $initialStock ??= 0;
    $pdo->beginTransaction();
    try {
        $brandName = registerProductBrand($pdo, $brandName);
        $stmt = $pdo->prepare('INSERT INTO products(code, name, fiado_price_usd, sale_price_usd, initial_stock, category_name, unit, allow_decimals, brand_name, presentation, aliases) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $stmt->execute([$code, $productKey, $fiadoPrice, $salePrice, $initialStock, $categoryName, $unit, $allowDecimals, $brandName, $presentation, json_encode($aliases, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
    return $productKey;
}

function saveUser(PDO $pdo, array $data): string
{
    $originalEmail = strtolower(trim((string)($data['original_email'] ?? $data['id'] ?? '')));
    $email = strtolower(text($data, 'email', 180));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/@gmail\.com$/i', $email)) {
        throw new ApiException('Ingresa una dirección válida de Gmail.');
    }
    $currentRole = null;
    $currentActive = 1;
    if ($originalEmail !== '') {
        $current = $pdo->prepare('SELECT role_name, is_active FROM users WHERE email = ?');
        $current->execute([$originalEmail]);
        $currentUser = $current->fetch();
        if ($currentUser === false) {
            throw new ApiException('El usuario ya no existe.', 404);
        }
        $currentRole = $currentUser['role_name'];
        $currentActive = (int)$currentUser['is_active'];
    }
    $roleName = trim((string)($data['role_name'] ?? ($currentRole ?: 'Administrador')));
    $role = $pdo->prepare('SELECT name FROM roles WHERE name = ?');
    $role->execute([$roleName]);
    $roleName = $role->fetchColumn();
    if ($roleName === false) {
        throw new ApiException('Selecciona un rol válido.');
    }
    if ($currentRole === 'Administrador' && $roleName !== 'Administrador' && $currentActive === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role_name = 'Administrador' AND is_active = 1")->fetchColumn() <= 1) {
        throw new ApiException('Asigna primero otro usuario al rol Administrador activo antes de cambiar este acceso.', 409);
    }

    if ($originalEmail !== '') {
        $stmt = $pdo->prepare('UPDATE users SET email = ?, role_name = ? WHERE email = ?');
        $stmt->execute([$email, $roleName, $originalEmail]);
        if (strcasecmp((string)($_SESSION['user_email'] ?? ''), $originalEmail) === 0) {
            $_SESSION['user_email'] = $email;
        }
        return $email;
    }
    $stmt = $pdo->prepare('INSERT INTO users(email, role_name) VALUES (?, ?)');
    $stmt->execute([$email, $roleName]);
    return $email;
}

function setUserActive(PDO $pdo, string $email, bool $isActive): void
{
    $email = strtolower(trim($email));
    if ($email === '') {
        throw new ApiException('Selecciona una cuenta válida.');
    }
    if (!$isActive && hash_equals(strtolower((string)($_SESSION['user_email'] ?? '')), $email)) {
        throw new ApiException('No puedes desactivar la cuenta con la que tienes la sesión abierta.', 409);
    }

    $stmt = $pdo->prepare('SELECT role_name, is_active FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $user = $stmt->fetch();
    if (!$user) {
        throw new ApiException('El usuario ya no existe.', 404);
    }
    if (!$isActive && $user['role_name'] === 'Administrador' && (int)$user['is_active'] === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role_name = 'Administrador' AND is_active = 1")->fetchColumn() <= 1) {
        throw new ApiException('Debe quedar al menos un usuario con el rol Administrador activo.', 409);
    }

    $pdo->prepare('UPDATE users SET is_active = ? WHERE email = ?')->execute([$isActive ? 1 : 0, $email]);
}

function saveRole(PDO $pdo, array $data): string
{
    $originalName = text($data, 'original_name', 80, false);
    $name = text($data, 'name', 80);
    $permissions = $data['permissions'] ?? [];
    if (!is_array($permissions)) {
        throw new ApiException('La lista de permisos no es válida.');
    }
    $allowedPermissions = rolePermissionCatalog();
    $permissions = array_values(array_unique(array_map('strval', $permissions)));
    if (array_diff($permissions, array_keys($allowedPermissions))) {
        throw new ApiException('El rol incluye un permiso desconocido.');
    }

    if (strcasecmp($name, 'Administrador') === 0 && $originalName === '') {
        throw new ApiException('El nombre Administrador está reservado para el rol protegido.');
    }
    if ($originalName !== '') {
        $existing = $pdo->prepare('SELECT is_system FROM roles WHERE name = ?');
        $existing->execute([$originalName]);
        $systemRole = $existing->fetchColumn();
        if ($systemRole === false) {
            throw new ApiException('El rol ya no existe.', 404);
        }
        if ((int)$systemRole === 1) {
            throw new ApiException('El rol Administrador está protegido y no se puede modificar.', 409);
        }
    }

    $pdo->beginTransaction();
    try {
        if ($originalName !== '') {
            $pdo->prepare('UPDATE roles SET name = ? WHERE name = ?')->execute([$name, $originalName]);
        } else {
            $pdo->prepare('INSERT INTO roles(name, is_system) VALUES (?, 0)')->execute([$name]);
        }
        $pdo->prepare('DELETE FROM role_permissions WHERE role_name = ?')->execute([$name]);
        $insertPermission = $pdo->prepare('INSERT INTO role_permissions(role_name, permission) VALUES (?, ?)');
        foreach ($permissions as $permission) {
            $insertPermission->execute([$name, $permission]);
        }
        $pdo->commit();
        return $name;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function generatedPurchaseCode(PDO $pdo, int $sequence, string $excludeId): string
{
    $base = str_pad((string)$sequence, 6, '0', STR_PAD_LEFT);
    $candidate = $base;
    $suffix = 1;
    $exists = $pdo->prepare('SELECT 1 FROM purchases WHERE id = ? AND id <> ?');
    do {
        $exists->execute([$candidate, $excludeId]);
        if ($exists->fetchColumn() === false) {
            return $candidate;
        }
        $candidate = $base . '-' . $suffix++;
    } while (true);
}

function savePaymentRows(PDO $pdo, string $entity, int|string $parentId, array $payments, ?float $fixedRate = null): void
{
    if (count($payments) > 100) {
        throw new ApiException('Registra un máximo de 100 pagos por operación.');
    }
    foreach ($payments as $payment) {
        if (!is_array($payment)) {
            throw new ApiException('Hay un pago inválido.');
        }
        if (trim((string)($payment['amount'] ?? '')) === '') {
            continue;
        }
        savePayment($pdo, $entity, [
            $entity . '_id' => $parentId,
            'amount' => $payment['amount'],
            'currency' => $payment['currency'] ?? '',
            'exchange_rate' => $fixedRate ?? ($payment['exchange_rate'] ?? ''),
        ], $entity === 'sale');
    }
}

function savePurchasePaymentRows(PDO $pdo, string $purchaseId, array $payments, ?float $fixedRate = null): void
{
    if (count($payments) > 100) {
        throw new ApiException('Registra un máximo de 100 pagos por operación.');
    }
    $existingQuery = $pdo->prepare('SELECT id FROM purchase_payments WHERE purchase_id = ?');
    $existingQuery->execute([$purchaseId]);
    $existingIds = array_fill_keys(array_map('strval', $existingQuery->fetchAll(PDO::FETCH_COLUMN)), true);
    $seenIds = [];
    $retainedIds = [];
    $update = $pdo->prepare('UPDATE purchase_payments SET amount = ?, currency = ?, exchange_rate = ? WHERE id = ? AND purchase_id = ?');

    foreach ($payments as $payment) {
        if (!is_array($payment)) {
            throw new ApiException('Hay un pago inválido.');
        }
        $paymentIdValue = trim((string)($payment['id'] ?? ''));
        if ($paymentIdValue !== '' && (!ctype_digit($paymentIdValue) || (int)$paymentIdValue < 1)) {
            throw new ApiException('El identificador de un pago no es válido.');
        }
        $paymentId = $paymentIdValue === '' ? 0 : (int)$paymentIdValue;
        if ($paymentId > 0) {
            $key = (string)$paymentId;
            if (!isset($existingIds[$key])) {
                throw new ApiException('Uno de los pagos no pertenece a esta compra.', 403);
            }
            if (isset($seenIds[$key])) {
                throw new ApiException('Un pago no puede aparecer más de una vez.');
            }
            $seenIds[$key] = true;
        }
        if (trim((string)($payment['amount'] ?? '')) === '') {
            continue;
        }

        if ($paymentId === 0) {
            savePayment($pdo, 'purchase', [
                'purchase_id' => $purchaseId,
                'amount' => $payment['amount'],
                'currency' => $payment['currency'] ?? '',
                'exchange_rate' => $fixedRate ?? ($payment['exchange_rate'] ?? ''),
            ], false);
            continue;
        }

        $amount = numberValue(['amount' => decimalInput($payment['amount'])], 'amount', 0.000001);
        $currency = currency($payment);
        $rate = $fixedRate ?? optionalNumberValue(['exchange_rate' => decimalInput($payment['exchange_rate'] ?? null)], 'exchange_rate', 0.000001);
        if ($rate === null) {
            if ($currency === 'BS') {
                throw new ApiException('Indica la tasa del pago para convertir bolívares a dólares.');
            }
            $rate = 1;
        }
        $update->execute([$amount, $currency, $rate, $paymentId, $purchaseId]);
        $retainedIds[(string)$paymentId] = true;
    }

    $delete = $pdo->prepare('DELETE FROM purchase_payments WHERE id = ? AND purchase_id = ?');
    foreach (array_keys($existingIds) as $paymentId) {
        if (!isset($retainedIds[$paymentId])) {
            $delete->execute([(int)$paymentId, $purchaseId]);
        }
    }
}

function savePurchase(PDO $pdo, array $data): string
{
    $originalId = text($data, 'original_id', 60, false);
    $id = text($data, 'id', 60, false);
    $isNew = $originalId === '';
    $supplierRif = text($data, 'supplier_id', 40);
    $date = validDate($data, 'purchase_date');
    $time = text($data, 'purchase_time', 5, false);
    if ($time !== '' && !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
        throw new ApiException('La hora indicada no es válida.');
    }
    $rate = optionalNumberValue($data, 'exchange_rate', 0.000001) ?? 0;
    $vatBs = optionalNumberValue($data, 'vat_bs', 0) ?? 0;
    if ($vatBs > 0 && $rate <= 0) {
        throw new ApiException('Indica la tasa de compra para convertir el I.V.A. a dólares.');
    }
    $vatUsd = $rate > 0 ? $vatBs / $rate : 0;
    $customer = text($data, 'customer_name', 180, false);
    $items = $data['items'] ?? [];
    if (!is_array($items) || count($items) < 1 || count($items) > 100) {
        throw new ApiException('Agrega al menos un producto a la compra.');
    }
    $payments = $data['payments'] ?? [];
    if (!is_array($payments)) {
        throw new ApiException('La lista de pagos no es válida.');
    }
    $supplier = $pdo->prepare('SELECT rif FROM suppliers WHERE rif = ?');
    $supplier->execute([$supplierRif]);
    if (!$supplier->fetch()) {
        throw new ApiException('Selecciona un proveedor válido.');
    }
    $pdo->beginTransaction();
    try {
        $stockBefore = [];
        $previousProductNames = [];
        $previousLatestProductNames = [];
        if (!$isNew) {
            if ($id === '') {
                $id = $originalId;
            }
            $oldItems = $pdo->prepare('SELECT product_name FROM purchase_products WHERE purchase_id = ?');
            $oldItems->execute([$originalId]);
            $previousProductNames = array_map('strval', $oldItems->fetchAll(PDO::FETCH_COLUMN));
            $latestPurchase = $pdo->prepare(<<<'SQL'
                SELECT purchase_record.id
                FROM purchase_products item
                JOIN purchases purchase_record ON purchase_record.id = item.purchase_id
                WHERE item.product_name = ?
                ORDER BY purchase_record.date DESC, purchase_record.time DESC, purchase_record.id DESC, item.id DESC
                LIMIT 1
                SQL);
            foreach ($previousProductNames as $productName) {
                $stockBefore[(string)$productName] = availableProductStock($pdo, (string)$productName);
                $latestPurchase->execute([$productName]);
                if ((string)$latestPurchase->fetchColumn() === $originalId) {
                    $previousLatestProductNames[] = (string)$productName;
                }
            }
            $stmt = $pdo->prepare('UPDATE purchases SET id = ?, supplier_rif = ?, date = ?, time = ?, exchange_rate = ?, customer_name = ?, vat_usd = ? WHERE id = ?');
            $stmt->execute([$id, $supplierRif, $date, $time, $rate, $customer, $vatUsd, $originalId]);
            if ($stmt->rowCount() === 0) {
                $exists = $pdo->prepare('SELECT id FROM purchases WHERE id = ?');
                $exists->execute([$originalId]);
                if (!$exists->fetch()) {
                    throw new ApiException('La compra ya no existe.', 404);
                }
            }
            $pdo->prepare('DELETE FROM purchase_products WHERE purchase_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM purchase_combos WHERE purchase_id = ?')->execute([$id]);
        } else {
            $needsGeneratedId = $id === '';
            $temporaryId = $needsGeneratedId ? 'PENDING-' . bin2hex(random_bytes(16)) : $id;
            $stmt = $pdo->prepare('INSERT INTO purchases(id, supplier_rif, date, time, exchange_rate, customer_name, vat_usd) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$temporaryId, $supplierRif, $date, $time, $rate, $customer, $vatUsd]);
            $sequence = (int)$pdo->query('SELECT COUNT(*) FROM purchases')->fetchColumn();
            $id = $temporaryId;
            if ($needsGeneratedId) {
                $id = generatedPurchaseCode($pdo, $sequence, $temporaryId);
                $pdo->prepare('UPDATE purchases SET id = ? WHERE id = ?')->execute([$id, $temporaryId]);
            }
        }
        $productInsert = $pdo->prepare('INSERT INTO products(code, name, fiado_price_usd, sale_price_usd, brand_name, presentation, aliases) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $comboLookup = $pdo->prepare('SELECT name, available_to_customers, fiado_price_usd FROM combos WHERE name = ?');
        $comboItemInsert = $pdo->prepare('INSERT INTO purchase_combos(purchase_id, combo_name, quantity, subtotal, currency) VALUES (?, ?, ?, ?, ?)');
        $insert = $pdo->prepare('INSERT INTO purchase_products(purchase_id, product_name, quantity, subtotal, currency, purchase_combo_id) VALUES (?, ?, ?, ?, ?, ?)');
        $itemsTotalBs = 0.0;
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new ApiException('Hay un producto de compra inválido.');
            }
            $description = text($item, 'description', 180);
            $itemCurrency = currency($item);
            $subtotal = numberValue($item, 'subtotal', 0);
            $quantity = numberValue($item, 'quantity', 0.000001);
            if ($itemCurrency === 'BS' && $rate <= 0) {
                throw new ApiException('Indica la tasa de compra para convertir subtotales en bolívares.');
            }
            $itemsTotalBs += $itemCurrency === 'BS' ? $subtotal : $subtotal * $rate;
            $comboLookup->execute([$description]);
            $combo = $comboLookup->fetch(PDO::FETCH_ASSOC);
            if ($combo) {
                $comboName = (string)$combo['name'];
                $components = comboComponents($pdo, $comboName);
                if (!$components) {
                    throw new ApiException('El combo seleccionado no tiene productos asociados.');
                }
                if ((int)$combo['available_to_customers'] === 1) {
                    $salePrice = numberValue(['sale_price_usd' => decimalInput($item['sale_price_usd'] ?? null)], 'sale_price_usd', 0);
                    $fiadoPrice = numberValue(['fiado_price_usd' => decimalInput($item['fiado_price_usd'] ?? null)], 'fiado_price_usd', 0);
                    $pdo->prepare('UPDATE combos SET sale_price_usd = ?, fiado_price_usd = ? WHERE name = ?')
                        ->execute([$salePrice, $fiadoPrice, $comboName]);
                    if (abs((float)$combo['fiado_price_usd'] - $fiadoPrice) > 0.0000001) {
                        updateOpenFiadoComboPrices($pdo, $comboName, $fiadoPrice);
                    }
                }
                $comboItemInsert->execute([$id, $comboName, $quantity, $subtotal, $itemCurrency]);
                $comboItemId = (int)$pdo->lastInsertId();
                $expanded = [];
                $weightTotal = 0.0;
                foreach ($components as $component) {
                    $componentQuantity = $quantity * (float)$component['quantity'];
                    $weight = $componentQuantity * latestProductUnitCostUsd($pdo, (string)$component['product_name']);
                    $expanded[] = [
                        'product_name' => (string)$component['product_name'],
                        'quantity' => $componentQuantity,
                        'weight' => $weight,
                    ];
                    $weightTotal += $weight;
                }
                if ($weightTotal <= 0) {
                    $weightTotal = array_sum(array_column($expanded, 'quantity'));
                    foreach ($expanded as &$component) {
                        $component['weight'] = $component['quantity'];
                    }
                    unset($component);
                }
                $remainingSubtotal = $subtotal;
                $lastIndex = count($expanded) - 1;
                foreach ($expanded as $index => $component) {
                    $allocation = $index === $lastIndex
                        ? $remainingSubtotal
                        : $subtotal * $component['weight'] / $weightTotal;
                    $remainingSubtotal -= $allocation;
                    $componentName = $component['product_name'];
                    if (!array_key_exists($componentName, $stockBefore)) {
                        $stockBefore[$componentName] = availableProductStock($pdo, $componentName);
                    }
                    $insert->execute([$id, $componentName, $component['quantity'], $allocation, $itemCurrency, $comboItemId]);
                }
                continue;
            }
            $salePrice = numberValue(['sale_price_usd' => decimalInput($item['sale_price_usd'] ?? null)], 'sale_price_usd', 0);
            $fiadoPrice = numberValue(['fiado_price_usd' => decimalInput($item['fiado_price_usd'] ?? null)], 'fiado_price_usd', 0);
            $productCode = trim((string)($item['product_code'] ?? ''));
            $productName = $productCode !== '' ? productNameByAlias($pdo, $productCode) : null;
            $productName ??= productNameByAlias($pdo, $description);
            if ($productName === null) {
                $productDisplayName = text($item, 'name', 180, false) ?: $description;
                $productCode = trim((string)($item['product_code'] ?? ''));
                $productCode = $productCode === '' ? generatedProductCode($pdo, $productDisplayName) : text($item, 'product_code', 80);
                $aliases = validateProductAliases($pdo, $productDisplayName, '', productAliasesFromInput([$description], $productDisplayName), $productCode);
                $brandName = registerProductBrand($pdo, text($item, 'brand_name', 100, false));
                $presentation = text($item, 'presentation', 80, false);
                $productName = productStorageKey($pdo, $productDisplayName, $productCode);
                $productInsert->execute([$productCode, $productName, $fiadoPrice, $salePrice, $brandName, $presentation, json_encode($aliases, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
            } else {
                updateProductPrices($pdo, $productName, $salePrice, $fiadoPrice);
            }
            validateProductQuantity($pdo, $productName, $quantity);
            if (!array_key_exists($productName, $stockBefore)) {
                $stockBefore[$productName] = availableProductStock($pdo, $productName);
            }
            $insert->execute([
                $id,
                $productName,
                $quantity,
                $subtotal,
                $itemCurrency,
                null,
            ]);
        }
        if ($vatBs > $itemsTotalBs + 0.005) {
            throw new ApiException('El I.V.A. no puede superar el total estimado de la compra.');
        }
        foreach ($stockBefore as $productName => $previousStock) {
            $productName = (string)$productName;
            $available = availableProductStock($pdo, $productName);
            if ($available < -0.0000001 && $available < $previousStock - 0.0000001) {
                throw new ApiException('No puedes reducir la compra: ya hay unidades fiadas de ' . $productName . '.');
            }
        }
        $deleteOrphanedProduct = $pdo->prepare(<<<'SQL'
            DELETE FROM products
            WHERE name = ?
              AND initial_stock = 0
              AND NOT EXISTS (SELECT 1 FROM purchase_products WHERE product_name = ?)
              AND NOT EXISTS (SELECT 1 FROM productions WHERE product_name = ?)
              AND NOT EXISTS (SELECT 1 FROM production_inputs WHERE product_name = ?)
              AND NOT EXISTS (SELECT 1 FROM recipe_inputs WHERE input_product_name = ?)
              AND NOT EXISTS (SELECT 1 FROM withdrawal_products WHERE product_name = ?)
              AND NOT EXISTS (SELECT 1 FROM withdrawal_combo_products WHERE product_name = ?)
              AND NOT EXISTS (SELECT 1 FROM fiado_products WHERE product_name = ?)
              AND NOT EXISTS (SELECT 1 FROM sale_products WHERE product_name = ?)
              AND NOT EXISTS (SELECT 1 FROM sale_combo_products WHERE product_name = ?)
            SQL);
        foreach (array_unique($previousProductNames) as $productName) {
            $deleteOrphanedProduct->execute([$productName, $productName, $productName, $productName, $productName, $productName, $productName, $productName, $productName, $productName]);
        }
        if (array_key_exists('payments', $data)) {
            if ($isNew) {
                savePaymentRows($pdo, 'purchase', $id, $payments, $rate > 0 ? $rate : null);
            } else {
                savePurchasePaymentRows($pdo, $id, $payments, $rate > 0 ? $rate : null);
            }
        }
        if ($isNew && !$payments && trim((string)($data['initial_payment_amount'] ?? '')) !== '') {
            savePayment($pdo, 'purchase', [
                'purchase_id' => $id,
                'amount' => $data['initial_payment_amount'],
                'currency' => $data['initial_payment_currency'] ?? '',
                'exchange_rate' => $rate > 0 ? $rate : '',
            ]);
        }
        $updatedProducts = $pdo->prepare('SELECT DISTINCT product_name FROM purchase_products WHERE purchase_id = ?');
        $updatedProducts->execute([$id]);
        $updatedProductNames = array_map('strval', $updatedProducts->fetchAll(PDO::FETCH_COLUMN));
        $productsToRecalculate = $previousLatestProductNames;
        if (!$isNew) {
            $latestPurchase = $pdo->prepare(<<<'SQL'
                SELECT purchase_record.id
                FROM purchase_products item
                JOIN purchases purchase_record ON purchase_record.id = item.purchase_id
                WHERE item.product_name = ?
                ORDER BY purchase_record.date DESC, purchase_record.time DESC, purchase_record.id DESC, item.id DESC
                LIMIT 1
                SQL);
            foreach ($updatedProductNames as $productName) {
                $latestPurchase->execute([$productName]);
                if ((string)$latestPurchase->fetchColumn() === $id) {
                    $productsToRecalculate[] = $productName;
                }
            }
            updateProductionInputUnitCosts($pdo, $productsToRecalculate);
        }
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function saveFiado(PDO $pdo, array $data): int
{
    $id = (int)($data['id'] ?? 0);
    $existingComboNames = [];
    if ($id > 0) {
        $existingCombos = $pdo->prepare('SELECT combo_name FROM fiado_combos WHERE fiado_id = ?');
        $existingCombos->execute([$id]);
        $existingComboNames = array_map('strval', $existingCombos->fetchAll(PDO::FETCH_COLUMN));
    }
    $clientNickname = text($data, 'client_id', 80);
    $date = validDate($data, 'fiado_date');
    $items = $data['items'] ?? [];
    if (!is_array($items) || count($items) < 1 || count($items) > 100) {
        throw new ApiException('Agrega al menos un producto al fiado.');
    }
    $payments = $data['payments'] ?? [];
    if (!is_array($payments)) {
        throw new ApiException('La lista de pagos no es válida.');
    }
    $normalizedItems = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            throw new ApiException('Hay un producto fiado inválido.');
        }
        $itemType = (string)($item['item_type'] ?? 'product');
        if (!in_array($itemType, ['product', 'combo'], true)) {
            throw new ApiException('Selecciona un producto o combo válido.');
        }
        $productName = trim((string)($item['product_id'] ?? ''));
        if ($productName === '') {
            throw new ApiException('Selecciona un producto o combo para el fiado.');
        }
        $unitPrice = optionalNumberValue(
            ['unit_price_usd' => decimalInput($item['unit_price_usd'] ?? null)],
            'unit_price_usd',
            0.000001
        );
        $normalizedItems[] = [
            'item_type' => $itemType,
            'product_id' => $productName,
            'quantity' => numberValue(['quantity' => decimalInput($item['quantity'] ?? null)], 'quantity', 0.000001),
            'unit_price_usd' => $unitPrice,
        ];
    }

    $pdo->beginTransaction();
    try {
        $client = $pdo->prepare('SELECT nickname FROM clients WHERE nickname = ?');
        $client->execute([$clientNickname]);
        if ($client->fetchColumn() === false) {
            $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute([$clientNickname]);
        }
        $isNew = $id < 1;
        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE fiados SET client_nickname = ?, date = ? WHERE id = ?');
            $stmt->execute([$clientNickname, $date, $id]);
            if ($stmt->rowCount() === 0) {
                $exists = $pdo->prepare('SELECT id FROM fiados WHERE id = ?');
                $exists->execute([$id]);
                if (!$exists->fetch()) {
                    throw new ApiException('El fiado ya no existe.', 404);
                }
            }
            $pdo->prepare('DELETE FROM fiado_products WHERE fiado_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM fiado_combos WHERE fiado_id = ?')->execute([$id]);
        } else {
            $stmt = $pdo->prepare('INSERT INTO fiados(client_nickname, date) VALUES (?, ?)');
            $stmt->execute([$clientNickname, $date]);
            $id = (int)$pdo->lastInsertId();
        }

        $insert = $pdo->prepare('INSERT INTO fiado_products(fiado_id, product_name, quantity, product_fiado_price_usd) VALUES (?, ?, ?, ?)');
        $product = $pdo->prepare('SELECT name, fiado_price_usd FROM products WHERE name = ?');
        $combo = $pdo->prepare('SELECT name, fiado_price_usd FROM combos WHERE name = ?');
        $insertCombo = $pdo->prepare('INSERT INTO fiado_combos(fiado_id, combo_name, quantity, combo_fiado_price_usd) VALUES (?, ?, ?, ?)');
        $insertComboProduct = $pdo->prepare('INSERT INTO fiado_combo_products(fiado_combo_item_id, product_name, quantity) VALUES (?, ?, ?)');
        foreach ($normalizedItems as $item) {
            if ($item['item_type'] === 'combo') {
                $combo->execute([$item['product_id']]);
                $comboRecord = $combo->fetch();
                if (!$comboRecord) {
                    throw new ApiException('Uno de los combos seleccionados ya no existe.');
                }
                if (!comboAvailableToCustomers($pdo, (string)$comboRecord['name']) && !in_array((string)$comboRecord['name'], $existingComboNames, true)) {
                    throw new ApiException('Este combo solo está disponible para compras.');
                }
                if (availableComboStock($pdo, (string)$comboRecord['name']) < $item['quantity']) {
                    throw new ApiException('No hay suficientes unidades disponibles del combo ' . $comboRecord['name'] . '.');
                }
                foreach (comboComponents($pdo, (string)$comboRecord['name']) as $component) {
                    validateProductQuantity($pdo, (string)$component['product_name'], $item['quantity'] * (float)$component['quantity']);
                }
                $unitPrice = $item['unit_price_usd'] ?? (float)$comboRecord['fiado_price_usd'];
                if ($unitPrice <= 0) {
                    throw new ApiException('Indica un precio de fiado para ' . $comboRecord['name'] . ' o actualízalo en Combos.');
                }
                $insertCombo->execute([$id, $comboRecord['name'], $item['quantity'], $unitPrice]);
                $comboItemId = (int)$pdo->lastInsertId();
                foreach (comboComponents($pdo, (string)$comboRecord['name']) as $component) {
                    $insertComboProduct->execute([$comboItemId, $component['product_name'], $component['quantity']]);
                }
                continue;
            }
            $product->execute([$item['product_id']]);
            $productRecord = $product->fetch();
            if (!$productRecord) {
                throw new ApiException('Uno de los productos seleccionados ya no existe.');
            }
            $productName = (string)$productRecord['name'];
            validateProductQuantity($pdo, $productName, (float)$item['quantity']);
            if (availableProductStock($pdo, $item['product_id']) + 0.0000001 < $item['quantity']) {
                throw new ApiException('No hay cantidad disponible suficiente de ' . $productName . '.');
            }
            $unitPrice = $item['unit_price_usd'] ?? (float)$productRecord['fiado_price_usd'];
            if ($unitPrice <= 0) {
                throw new ApiException('Indica un precio de fiado para ' . $productName . ' o actualízalo en Productos.');
            }
            $insert->execute([$id, $productName, $item['quantity'], $unitPrice]);
        }
        savePaymentRows($pdo, 'fiado', $id, $payments);
        if ($isNew && !$payments && trim((string)($data['initial_payment_amount'] ?? '')) !== '') {
            savePayment($pdo, 'fiado', [
                'fiado_id' => $id,
                'amount' => $data['initial_payment_amount'],
                'currency' => $data['initial_payment_currency'] ?? '',
                'exchange_rate' => $data['initial_payment_exchange_rate'] ?? '',
            ]);
        }
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function combineFiados(PDO $pdo, array $data): int
{
    $fiadoId = (int)($data['id'] ?? 0);
    if ($fiadoId < 1) {
        throw new ApiException('Selecciona un fiado válido.');
    }

    $pdo->beginTransaction();
    try {
        $fiado = $pdo->prepare('SELECT client_nickname, date FROM fiados WHERE id = ?');
        $fiado->execute([$fiadoId]);
        $record = $fiado->fetch();
        if (!$record) {
            throw new ApiException('El fiado ya no existe.', 404);
        }

        $matchingFiados = $pdo->prepare('SELECT id FROM fiados WHERE client_nickname = ? AND date = ? ORDER BY id');
        $matchingFiados->execute([$record['client_nickname'], $record['date']]);
        $fiadoIds = array_map('intval', $matchingFiados->fetchAll(PDO::FETCH_COLUMN));
        if (count($fiadoIds) < 2) {
            throw new ApiException('No hay otros fiados de este cliente en la misma fecha para combinar.', 409);
        }

        $moveItems = $pdo->prepare('UPDATE fiado_products SET fiado_id = ? WHERE fiado_id = ?');
        $moveComboItems = $pdo->prepare('UPDATE fiado_combos SET fiado_id = ? WHERE fiado_id = ?');
        $movePayments = $pdo->prepare('UPDATE fiado_payments SET fiado_id = ? WHERE fiado_id = ?');
        $deleteFiado = $pdo->prepare('DELETE FROM fiados WHERE id = ?');
        foreach ($fiadoIds as $sourceId) {
            if ($sourceId === $fiadoId) {
                continue;
            }
            $moveItems->execute([$fiadoId, $sourceId]);
            $moveComboItems->execute([$fiadoId, $sourceId]);
            $movePayments->execute([$fiadoId, $sourceId]);
            $deleteFiado->execute([$sourceId]);
        }

        $pdo->commit();
        return $fiadoId;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function saveProduction(PDO $pdo, array $data): int
{
    $id = (int)($data['id'] ?? 0);
    $date = validDate($data, 'production_date');
    $quantity = numberValue(['quantity' => decimalInput($data['quantity'] ?? null)], 'quantity', 0.000001);
    $salePrice = optionalNumberValue(
        ['sale_price_usd' => decimalInput($data['sale_price_usd'] ?? null)],
        'sale_price_usd',
        0
    );
    $fiadoPrice = optionalNumberValue(
        ['fiado_price_usd' => decimalInput($data['fiado_price_usd'] ?? null)],
        'fiado_price_usd',
        0
    );
    $requestedProductName = text($data, 'production_description', 180);
    $comboName = $pdo->prepare('SELECT name FROM combos WHERE name = ?');
    $comboName->execute([$requestedProductName]);
    if ($comboName->fetchColumn() !== false) {
        throw new ApiException('Ese nombre ya está asignado a un combo. Usa otro nombre para el producto producido.');
    }
    $inputRows = $data['inputs'] ?? [];
    if (!is_array($inputRows) || count($inputRows) > 100) {
        throw new ApiException('Revisa los insumos de la producción.');
    }
    $requestedInputs = [];
    foreach ($inputRows as $input) {
        if (!is_array($input)) {
            throw new ApiException('Hay un insumo inválido.');
        }
        $inputName = trim((string)($input['product_name'] ?? ''));
        $inputQuantity = trim((string)($input['quantity'] ?? ''));
        if ($inputName === '' && $inputQuantity === '') {
            continue;
        }
        if ($inputName === '') {
            throw new ApiException('Selecciona el producto de cada insumo.');
        }
        $requestedInputs[] = [
            'product_name' => $inputName,
            'quantity' => numberValue(['quantity' => decimalInput($inputQuantity)], 'quantity', 0.000001),
        ];
    }
    $saveRecipe = in_array($data['save_recipe'] ?? false, [true, 1, '1', 'true', 'on'], true);

    $pdo->beginTransaction();
    try {
        $previousProductName = '';
        $previousInputCosts = [];
        if ($id > 0) {
            $current = $pdo->prepare('SELECT product_name FROM productions WHERE id = ?');
            $current->execute([$id]);
            $previousProductName = (string)$current->fetchColumn();
            if ($previousProductName === '') {
                throw new ApiException('La producción ya no existe.', 404);
            }
            $previous = $pdo->prepare('SELECT product_name, unit_cost_usd FROM production_inputs WHERE production_id = ?');
            $previous->execute([$id]);
            $previousInputCosts = array_column($previous->fetchAll(PDO::FETCH_ASSOC), 'unit_cost_usd', 'product_name');
        }

            $productQuery = $pdo->prepare('SELECT name, code, sale_price_usd, fiado_price_usd FROM products WHERE name = ?');
        $productName = productNameByAlias($pdo, trim((string)($data['product_code'] ?? '')))
            ?? productNameByAlias($pdo, trim((string)($data['production_product_id'] ?? '')))
            ?? productNameByAlias($pdo, $requestedProductName);
        $productQuery->execute([$productName ?? '']);
        $product = $productQuery->fetch();
        $newProduct = null;
        if (!$product) {
            $productDisplayName = text($data, 'name', 180, false) ?: $requestedProductName;
            $productCode = trim((string)($data['product_code'] ?? ''));
            $productCode = $productCode === '' ? generatedProductCode($pdo, $productDisplayName) : text($data, 'product_code', 80);
            $aliases = validateProductAliases($pdo, $productDisplayName, '', productAliasesFromInput([$requestedProductName], $productDisplayName), $productCode);
            $brandName = text($data, 'brand_name', 100, false);
            $presentation = text($data, 'presentation', 80, false);
            $productName = productStorageKey($pdo, $productDisplayName, $productCode);
            $newProduct = ['code' => $productCode, 'name' => $productName, 'brand_name' => $brandName, 'presentation' => $presentation, 'aliases' => $aliases];
        } else {
            $productName = (string)$product['name'];
        }
        $normalizedInputs = [];
        foreach ($requestedInputs as $input) {
            $inputName = productNameByAlias($pdo, $input['product_name']);
            if ($inputName !== null && $inputName === $productName) {
                throw new ApiException('El producto producido no puede consumirse como uno de sus propios insumos.');
            }
            $productQuery->execute([$inputName ?? '']);
            $inputProduct = $productQuery->fetch();
            if (!$inputProduct) {
                throw new ApiException('Registra primero cada producto usado como insumo.');
            }
            $inputKey = (string)$inputProduct['name'];
            validateProductQuantity($pdo, $inputKey, (float)$input['quantity']);
            $key = mb_strtolower($inputKey);
            if (!isset($normalizedInputs[$key])) {
                $normalizedInputs[$key] = ['product_name' => $inputKey, 'quantity' => 0.0];
            }
            $normalizedInputs[$key]['quantity'] += $input['quantity'];
        }

        $affectedNames = array_unique(array_merge([$previousProductName, $productName], array_keys($previousInputCosts), array_column($normalizedInputs, 'product_name')));
        $stockBefore = [];
        foreach (array_filter($affectedNames, static fn(string $name): bool => $name !== '') as $stockProductName) {
            $stockBefore[$stockProductName] = availableProductStock($pdo, (string)$stockProductName);
        }

        if ($newProduct !== null) {
            $brandName = registerProductBrand($pdo, $newProduct['brand_name']);
            $pdo->prepare('INSERT INTO products(code, name, fiado_price_usd, sale_price_usd, brand_name, presentation, aliases) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$newProduct['code'], $newProduct['name'], $fiadoPrice ?? 0, $salePrice ?? 0, $brandName, $newProduct['presentation'], json_encode($newProduct['aliases'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
            $product = ['sale_price_usd' => 0, 'fiado_price_usd' => 0];
        }
        validateProductQuantity($pdo, $productName, $quantity);
        $salePrice ??= (float)$product['sale_price_usd'];
        $fiadoPrice ??= (float)$product['fiado_price_usd'];
        updateProductPrices($pdo, $productName, $salePrice, $fiadoPrice);

        foreach ($normalizedInputs as &$input) {
            $input['unit_cost_usd'] = array_key_exists($input['product_name'], $previousInputCosts)
                ? (float)$previousInputCosts[$input['product_name']]
                : latestProductUnitCostUsd($pdo, $input['product_name']);
        }
        unset($input);

        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE productions SET product_name = ?, date = ?, quantity = ? WHERE id = ?');
            $stmt->execute([$productName, $date, $quantity, $id]);
            $pdo->prepare('DELETE FROM production_inputs WHERE production_id = ?')->execute([$id]);
        } else {
            $stmt = $pdo->prepare('INSERT INTO productions(product_name, date, quantity) VALUES (?, ?, ?)');
            $stmt->execute([$productName, $date, $quantity]);
            $id = (int)$pdo->lastInsertId();
        }

        $insertInput = $pdo->prepare('INSERT INTO production_inputs(production_id, product_name, quantity, unit_cost_usd) VALUES (?, ?, ?, ?)');
        foreach ($normalizedInputs as $input) {
            $insertInput->execute([$id, $input['product_name'], $input['quantity'], $input['unit_cost_usd']]);
        }

        if ($saveRecipe) {
            storeProductionRecipe($pdo, $productName, array_values($normalizedInputs));
        }

        foreach ($stockBefore as $stockProductName => $previousStock) {
            $available = availableProductStock($pdo, $stockProductName);
            if ($available < -0.0000001 && $available < $previousStock - 0.0000001) {
                throw new ApiException('No puedes registrar o reducir esta producción: la cantidad disponible no alcanza para cubrir los insumos de ' . $stockProductName . '.');
            }
        }

        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function saveWithdrawal(PDO $pdo, array $data): int
{
    $id = (int)($data['id'] ?? 0);
    $itemType = (string)($data['item_type'] ?? 'product');
    if (!in_array($itemType, ['product', 'combo'], true)) {
        throw new ApiException('Selecciona un producto o combo válido.');
    }
    $itemName = text($data, $itemType === 'combo' ? 'combo_name' : 'product_name', 180);
    $date = validDate($data, 'withdrawal_date');
    $quantity = numberValue(['quantity' => decimalInput($data['quantity'] ?? null)], 'quantity', 0.000001);
    $reason = text($data, 'reason', 16);
    if (!in_array($reason, ['personal', 'gift', 'lost', 'damaged'], true)) {
        throw new ApiException('Selecciona un motivo válido: consumo, regalo, extravío o daño.');
    }

    $pdo->beginTransaction();
    try {
        $userEmail = trim((string)($_SESSION['user_email'] ?? ''));
        $user = $pdo->prepare('SELECT email FROM users WHERE email = ?');
        $user->execute([$userEmail]);
        $userEmail = $user->fetchColumn();
        if ($userEmail === false) {
            throw new ApiException('Tu sesión ha expirado. Inicia sesión nuevamente.', 401);
        }

        $previousItemType = '';
        $previousItemName = '';
        $previousSalePrice = null;
        $stockBefore = [];
        if ($id > 0) {
            $exists = $pdo->prepare('SELECT id FROM withdrawals WHERE id = ?');
            $exists->execute([$id]);
            if (!$exists->fetchColumn()) {
                throw new ApiException('El retiro ya no existe.', 404);
            }

            $previousProducts = $pdo->prepare('SELECT product_name, sale_price_usd FROM withdrawal_products WHERE withdrawal_id = ?');
            $previousProducts->execute([$id]);
            $previousProductRows = $previousProducts->fetchAll();
            $previousCombos = $pdo->prepare('SELECT id, combo_name, sale_price_usd FROM withdrawal_combos WHERE withdrawal_id = ?');
            $previousCombos->execute([$id]);
            $previousComboRows = $previousCombos->fetchAll();
            if ($previousProductRows && $previousComboRows) {
                throw new ApiException('El retiro tiene productos y combos asociados; no se puede editar de forma segura.', 409);
            }
            if ($previousProductRows) {
                $previousItemType = 'product';
                $previousItemName = (string)$previousProductRows[0]['product_name'];
                $previousSalePrice = $previousProductRows[0]['sale_price_usd'];
                foreach ($previousProductRows as $previousProduct) {
                    $stockBefore[(string)$previousProduct['product_name']] = availableProductStock($pdo, (string)$previousProduct['product_name']);
                }
            } elseif ($previousComboRows) {
                $previousItemType = 'combo';
                $previousItemName = (string)$previousComboRows[0]['combo_name'];
                $previousSalePrice = $previousComboRows[0]['sale_price_usd'];
                $previousNames = $pdo->prepare(<<<'SQL'
                    SELECT DISTINCT snapshot.product_name
                    FROM withdrawal_combo_products snapshot
                    JOIN withdrawal_combos item ON item.id = snapshot.withdrawal_combo_id
                    WHERE item.withdrawal_id = ?
                    SQL);
                $previousNames->execute([$id]);
                foreach (array_map('strval', $previousNames->fetchAll(PDO::FETCH_COLUMN)) as $name) {
                    $stockBefore[$name] = availableProductStock($pdo, $name);
                }
            }
        }

        $salePrice = null;
        $components = [];
        if ($itemType === 'product') {
            $itemQuery = $pdo->prepare('SELECT name, sale_price_usd FROM products WHERE name = ?');
            $itemQuery->execute([$itemName]);
            $itemRecord = $itemQuery->fetch();
            if (!$itemRecord) {
                throw new ApiException('Selecciona un producto válido del inventario.');
            }
            $itemName = (string)$itemRecord['name'];
            $salePrice = (float)$itemRecord['sale_price_usd'];
            validateProductQuantity($pdo, $itemName, $quantity);
        } else {
            $itemQuery = $pdo->prepare('SELECT name, sale_price_usd FROM combos WHERE name = ?');
            $itemQuery->execute([$itemName]);
            $itemRecord = $itemQuery->fetch();
            if (!$itemRecord) {
                throw new ApiException('Selecciona un combo válido del inventario.');
            }
            $itemName = (string)$itemRecord['name'];
            $salePrice = (float)$itemRecord['sale_price_usd'];
            $isExistingCombo = $previousItemType === 'combo' && strcasecmp($previousItemName, $itemName) === 0;
            if (!comboAvailableToCustomers($pdo, $itemName) && !$isExistingCombo) {
                throw new ApiException('Este combo solo está disponible para compras.');
            }
            $components = comboComponents($pdo, $itemName);
            if (!$components) {
                throw new ApiException('El combo seleccionado no tiene productos asociados.');
            }
            foreach ($components as $component) {
                $productName = (string)$component['product_name'];
                validateProductQuantity($pdo, $productName, $quantity * (float)$component['quantity']);
            }
        }

        if ($previousItemType === $itemType && strcasecmp($previousItemName, $itemName) === 0 && $previousSalePrice !== null) {
            $salePrice = (float)$previousSalePrice;
        }

        if ($id > 0) {
            $pdo->prepare('UPDATE withdrawals SET date = ?, reason = ? WHERE id = ?')->execute([$date, $reason, $id]);
            $pdo->prepare('DELETE FROM withdrawal_products WHERE withdrawal_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM withdrawal_combos WHERE withdrawal_id = ?')->execute([$id]);
        } else {
            $pdo->prepare('INSERT INTO withdrawals(date, reason, user_email) VALUES (?, ?, ?)')->execute([$date, $reason, $userEmail]);
            $id = (int)$pdo->lastInsertId();
        }

        if ($itemType === 'product') {
            $stockBefore[$itemName] ??= availableProductStock($pdo, $itemName);
            $pdo->prepare('INSERT INTO withdrawal_products(withdrawal_id, product_name, quantity, sale_price_usd) VALUES (?, ?, ?, ?)')
                ->execute([$id, $itemName, $quantity, $salePrice]);
        } else {
            $pdo->prepare('INSERT INTO withdrawal_combos(withdrawal_id, combo_name, quantity, sale_price_usd) VALUES (?, ?, ?, ?)')
                ->execute([$id, $itemName, $quantity, $salePrice]);
            $comboId = (int)$pdo->lastInsertId();
            $insertComponent = $pdo->prepare('INSERT INTO withdrawal_combo_products(withdrawal_combo_id, product_name, quantity) VALUES (?, ?, ?)');
            foreach ($components as $component) {
                $productName = (string)$component['product_name'];
                $stockBefore[$productName] ??= availableProductStock($pdo, $productName);
                $insertComponent->execute([$comboId, $productName, (float)$component['quantity']]);
            }
        }

        foreach ($stockBefore as $productName => $previousStock) {
            $available = availableProductStock($pdo, (string)$productName);
            if ($available < -0.0000001 && $available < $previousStock - 0.0000001) {
                $message = $itemType === 'combo'
                    ? 'No puedes retirar más unidades del combo: no hay cantidad disponible suficiente de ' . $productName . '.'
                    : 'No puedes retirar más unidades de ' . $productName . ' de las que hay disponibles.';
                throw new ApiException($message);
            }
        }
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function savePayment(PDO $pdo, string $entity, array $data, bool $allowPartialSale = false): int
{
    if (!in_array($entity, ['purchase', 'fiado', 'sale'], true)) {
        throw new ApiException('El tipo de pago no es válido.');
    }
    $parentId = $entity === 'purchase'
        ? trim((string)($data['purchase_id'] ?? ''))
        : (int)($data[$entity . '_id'] ?? 0);
    if ($parentId === '' || $parentId === 0) {
        throw new ApiException('Selecciona un registro válido para asociar el pago.');
    }
    $amount = numberValue(['amount' => decimalInput($data['amount'] ?? null)], 'amount', 0.000001);
    $currency = currency($data);
    $rate = optionalNumberValue(['exchange_rate' => decimalInput($data['exchange_rate'] ?? null)], 'exchange_rate', 0.000001);
    if ($rate === null) {
        if ($currency === 'BS') {
            throw new ApiException('Indica la tasa del pago para convertir bolívares a dólares.');
        }
        $rate = 1;
    }
    $parentTable = ['purchase' => 'purchases', 'fiado' => 'fiados', 'sale' => 'sales'][$entity];
    $paymentTable = ['purchase' => 'purchase_payments', 'fiado' => 'fiado_payments', 'sale' => 'sale_payments'][$entity];
    $exists = $pdo->prepare("SELECT id FROM {$parentTable} WHERE id = ?");
    $exists->execute([$parentId]);
    if (!$exists->fetch()) {
        throw new ApiException('El registro asociado ya no existe.', 404);
    }
    if ($entity === 'sale') {
        $total = $pdo->prepare('SELECT COALESCE((SELECT SUM(quantity * unit_price_usd) FROM sale_products WHERE sale_id = ?), 0) + COALESCE((SELECT SUM(quantity * unit_price_usd) FROM sale_combos WHERE sale_id = ?), 0)');
        $total->execute([$parentId, $parentId]);
        $paid = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN currency = 'BS' THEN amount / exchange_rate ELSE amount END), 0) FROM sale_payments WHERE sale_id = ?");
        $paid->execute([$parentId]);
        $balance = (float)$total->fetchColumn() - (float)$paid->fetchColumn();
        $amountUsd = $currency === 'BS' ? $amount / $rate : $amount;
        if ($balance <= 0.005) {
            throw new ApiException('La venta ya está pagada por completo.');
        }
        if (round($amountUsd, 2) > round(max(0, $balance), 2) + 0.0000001) {
            throw new ApiException('El pago no puede superar el pago pendiente de la venta.');
        }
        if (!$allowPartialSale && round($amountUsd, 2) !== round($balance, 2)) {
            throw new ApiException('Una venta se registra pagada; el pago debe cubrir todo el saldo restante.');
        }
    }
    $stmt = $pdo->prepare("INSERT INTO {$paymentTable}({$entity}_id, amount, currency, exchange_rate) VALUES (?, ?, ?, ?)");
    $stmt->execute([$parentId, $amount, $currency, $rate]);
    return (int)$pdo->lastInsertId();
}

function saveClientFiadoPayment(PDO $pdo, array $data): int
{
    $clientId = text($data, 'client_id', 80);
    $payments = $data['payments'] ?? (array_key_exists('amount', $data) ? [$data] : null);
    if (!is_array($payments) || !array_is_list($payments) || !$payments || count($payments) > 100) {
        throw new ApiException('Agrega entre 1 y 100 pagos.');
    }
    $normalizedPayments = [];
    $totalAmountUsd = 0.0;
    foreach ($payments as $payment) {
        if (!is_array($payment)) {
            throw new ApiException('La lista de pagos no es válida.');
        }
        $rawAmount = $payment['amount'] ?? '';
        if (!is_string($rawAmount) && !is_numeric($rawAmount)) {
            throw new ApiException('Revisa los valores numéricos ingresados.');
        }
        if (trim((string)$rawAmount) === '') {
            continue;
        }
        $amount = numberValue(['amount' => decimalInput($rawAmount)], 'amount', 0.000001);
        $paymentCurrency = currency($payment);
        $rate = optionalNumberValue(['exchange_rate' => decimalInput($payment['exchange_rate'] ?? null)], 'exchange_rate', 0.000001);
        if ($rate === null) {
            if ($paymentCurrency === 'BS') {
                throw new ApiException('Indica la tasa del pago para convertir bolívares a dólares.');
            }
            $rate = 1;
        }
        $amountUsd = $paymentCurrency === 'BS' ? $amount / $rate : $amount;
        $normalizedPayments[] = ['amount_usd' => $amountUsd, 'currency' => $paymentCurrency, 'exchange_rate' => $rate];
        $totalAmountUsd += $amountUsd;
    }
    if (!$normalizedPayments) {
        throw new ApiException('Agrega al menos un pago.');
    }

    $pdo->beginTransaction();
    try {
        $lockClause = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $client = $pdo->prepare('SELECT nickname FROM clients WHERE nickname = ?' . $lockClause);
        $client->execute([$clientId]);
        if ($client->fetchColumn() === false) {
            throw new ApiException('El cliente ya no existe.', 404);
        }

        $stmt = $pdo->prepare(<<<'SQL'
            SELECT f.id,
                   COALESCE((SELECT SUM(i.quantity * i.product_fiado_price_usd)
                             FROM fiado_products i WHERE i.fiado_id = f.id), 0) +
                   COALESCE((SELECT SUM(i.quantity * i.combo_fiado_price_usd)
                             FROM fiado_combos i WHERE i.fiado_id = f.id), 0) AS total_usd,
                   COALESCE((SELECT SUM(CASE WHEN p.currency = 'BS' THEN p.amount / NULLIF(p.exchange_rate, 0) ELSE p.amount END)
                             FROM fiado_payments p WHERE p.fiado_id = f.id), 0) AS paid_usd
            FROM fiados f
            WHERE f.client_nickname = ?
            ORDER BY f.date, f.id
            SQL);
        $stmt->execute([$clientId]);
        $openFiados = [];
        $totalBalance = 0.0;
        foreach ($stmt->fetchAll() as $fiado) {
            $balance = round((float)$fiado['total_usd'] - (float)$fiado['paid_usd'], 2);
            if ($balance <= 0.005) {
                continue;
            }
            $openFiados[] = ['id' => (int)$fiado['id'], 'balance' => $balance];
            $totalBalance += $balance;
        }
        if (!$openFiados) {
            throw new ApiException('Este cliente no tiene fiados pendientes.');
        }
        if ($totalAmountUsd > $totalBalance + 0.0000001) {
            throw new ApiException('El pago no puede superar el total pendiente de los fiados del cliente.');
        }

        $affectedFiados = [];
        $insert = $pdo->prepare('INSERT INTO fiado_payments(fiado_id, amount, currency, exchange_rate) VALUES (?, ?, ?, ?)');
        foreach ($normalizedPayments as $payment) {
            $remainingUsd = $payment['amount_usd'];
            foreach ($openFiados as &$fiado) {
                if ($remainingUsd <= 0.0000001) {
                    break;
                }
                if ($fiado['balance'] <= 0.0000001) {
                    continue;
                }
                $allocatedUsd = min($remainingUsd, $fiado['balance']);
                $allocatedAmount = $payment['currency'] === 'BS' ? $allocatedUsd * $payment['exchange_rate'] : $allocatedUsd;
                $insert->execute([$fiado['id'], $allocatedAmount, $payment['currency'], $payment['exchange_rate']]);
                $fiado['balance'] -= $allocatedUsd;
                $remainingUsd -= $allocatedUsd;
                $affectedFiados[$fiado['id']] = true;
            }
            unset($fiado);
        }

        $pdo->commit();
        return count($affectedFiados);
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function savePaymentBatch(PDO $pdo, string $entity, array $data): void
{
    if (!in_array($entity, ['purchase', 'fiado'], true)) {
        throw new ApiException('Solo se pueden registrar varios pagos a compras o fiados.');
    }
    $parentId = $entity === 'purchase' ? trim((string)($data['purchase_id'] ?? '')) : (int)($data['fiado_id'] ?? 0);
    $payments = $data['payments'] ?? [];
    if (!is_array($payments) || !$payments || !array_filter($payments, static fn(mixed $payment): bool => is_array($payment) && trim((string)($payment['amount'] ?? '')) !== '')) {
        throw new ApiException('Agrega al menos un pago.');
    }
    $fixedRate = $entity === 'purchase' ? optionalNumberValue($data, 'exchange_rate', 0.000001) : null;
    $pdo->beginTransaction();
    try {
        savePaymentRows($pdo, $entity, $parentId, $payments, $fixedRate);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function deletePayment(PDO $pdo, string $entity, array $data): void
{
    if (!in_array($entity, ['purchase', 'fiado', 'sale'], true)) {
        throw new ApiException('El tipo de pago no es válido.');
    }
    $table = ['purchase' => 'purchase_payments', 'fiado' => 'fiado_payments', 'sale' => 'sale_payments'][$entity];
    $paymentId = (int)($data['id'] ?? 0);
    if ($entity === 'sale') {
        $payment = $pdo->prepare('SELECT sale_id, amount, currency, exchange_rate FROM sale_payments WHERE id = ?');
        $payment->execute([$paymentId]);
        $record = $payment->fetch();
        if (!$record) {
            throw new ApiException('El pago ya no existe.', 404);
        }
        $saleId = (int)$record['sale_id'];
        $total = $pdo->prepare('SELECT COALESCE((SELECT SUM(quantity * unit_price_usd) FROM sale_products WHERE sale_id = ?), 0) + COALESCE((SELECT SUM(quantity * unit_price_usd) FROM sale_combos WHERE sale_id = ?), 0)');
        $total->execute([$saleId, $saleId]);
        $paid = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN currency = 'BS' THEN amount / exchange_rate ELSE amount END), 0) FROM sale_payments WHERE sale_id = ?");
        $paid->execute([$saleId]);
        $removed = $record['currency'] === 'BS' ? (float)$record['amount'] / (float)$record['exchange_rate'] : (float)$record['amount'];
        if (round((float)$paid->fetchColumn() - $removed, 2) !== round((float)$total->fetchColumn(), 2)) {
            throw new ApiException('No puedes eliminar un pago si la venta dejaría de estar pagada por completo.');
        }
    }
    $stmt = $pdo->prepare("DELETE FROM {$table} WHERE id = ?");
    $stmt->execute([$paymentId]);
    if ($stmt->rowCount() === 0) {
        throw new ApiException('El pago ya no existe.', 404);
    }
}

function saveSale(PDO $pdo, array $data): int
{
    $id = (int)($data['id'] ?? 0);
    $isNew = $id < 1;
    $existingComboNames = [];
    if ($id > 0) {
        $existingCombos = $pdo->prepare('SELECT combo_name FROM sale_combos WHERE sale_id = ?');
        $existingCombos->execute([$id]);
        $existingComboNames = array_map('strval', $existingCombos->fetchAll(PDO::FETCH_COLUMN));
    }
    $clientNickname = text($data, 'client_id', 80);
    $date = validDate($data, 'sale_date');
    $items = $data['items'] ?? [];
    if (!is_array($items) || count($items) < 1 || count($items) > 100) {
        throw new ApiException('Agrega al menos un producto o combo a la venta.');
    }
    $payments = $data['payments'] ?? [];
    if (!is_array($payments)) {
        throw new ApiException('La lista de pagos no es válida.');
    }
    if (!$payments && $isNew && trim((string)($data['initial_payment_amount'] ?? '')) !== '') {
        $payments = [[
            'amount' => $data['initial_payment_amount'],
            'currency' => $data['initial_payment_currency'] ?? '',
            'exchange_rate' => $data['initial_payment_exchange_rate'] ?? '',
        ]];
    }
    if (count($payments) > 100) {
        throw new ApiException('Registra un máximo de 100 pagos por venta.');
    }

    $pdo->beginTransaction();
    try {
        $client = $pdo->prepare('SELECT nickname FROM clients WHERE nickname = ?');
        $client->execute([$clientNickname]);
        if ($client->fetchColumn() === false) {
            $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute([$clientNickname]);
        }
        $clientValue = $clientNickname;
        if ($id > 0) {
            $exists = $pdo->prepare('SELECT id FROM sales WHERE id = ?');
            $exists->execute([$id]);
            if (!$exists->fetchColumn()) {
                throw new ApiException('La venta ya no existe.', 404);
            }
            $pdo->prepare('UPDATE sales SET date = ?, client_nickname = ? WHERE id = ?')->execute([$date, $clientValue, $id]);
            $pdo->prepare('DELETE FROM sale_products WHERE sale_id = ?')->execute([$id]);
            $pdo->prepare('DELETE FROM sale_combos WHERE sale_id = ?')->execute([$id]);
        } else {
            $pdo->prepare('INSERT INTO sales(date, client_nickname) VALUES (?, ?)')->execute([$date, $clientValue]);
            $id = (int)$pdo->lastInsertId();
        }

        $normalizedItems = [];
        $productRequirements = [];
        $productQuery = $pdo->prepare('SELECT name, sale_price_usd FROM products WHERE name = ?');
        $comboQuery = $pdo->prepare('SELECT name, sale_price_usd FROM combos WHERE name = ?');
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new ApiException('Hay un artículo inválido en la venta.');
            }
            $itemType = (string)($item['item_type'] ?? '');
            $requestedName = trim((string)($item['product_id'] ?? ''));
            if (!in_array($itemType, ['product', 'combo'], true) || $requestedName === '' || mb_strlen($requestedName) > 180) {
                throw new ApiException('Selecciona un producto o combo válido para la venta.');
            }
            $quantity = numberValue(['quantity' => decimalInput($item['quantity'] ?? null)], 'quantity', 0.000001);
            $requestedPrice = optionalNumberValue(
                ['unit_price_usd' => decimalInput($item['unit_price_usd'] ?? null)],
                'unit_price_usd',
                0,
                999999999
            );
            $components = [];
            if ($itemType === 'product') {
                $productQuery->execute([$requestedName]);
                $record = $productQuery->fetch();
                if (!$record) {
                    throw new ApiException('Selecciona productos existentes del inventario.');
                }
                $name = (string)$record['name'];
                $price = $requestedPrice ?? (float)$record['sale_price_usd'];
                validateProductQuantity($pdo, $name, $quantity);
                $key = mb_strtolower($name);
                $productRequirements[$key] ??= ['name' => $name, 'quantity' => 0.0];
                $productRequirements[$key]['quantity'] += $quantity;
            } else {
                $comboQuery->execute([$requestedName]);
                $record = $comboQuery->fetch();
                if (!$record) {
                    throw new ApiException('Selecciona combos existentes del inventario.');
                }
                if (!comboAvailableToCustomers($pdo, (string)$record['name']) && !in_array((string)$record['name'], $existingComboNames, true)) {
                    throw new ApiException('Este combo solo está disponible para compras.');
                }
                $name = (string)$record['name'];
                $price = $requestedPrice ?? (float)$record['sale_price_usd'];
                $components = comboComponents($pdo, $name);
                if (!$components) {
                    throw new ApiException('El combo seleccionado no tiene productos asociados.');
                }
                foreach ($components as $component) {
                    $componentName = (string)$component['product_name'];
                    validateProductQuantity($pdo, $componentName, $quantity * (float)$component['quantity']);
                    $key = mb_strtolower($componentName);
                    $productRequirements[$key] ??= ['name' => $componentName, 'quantity' => 0.0];
                    $productRequirements[$key]['quantity'] += $quantity * (float)$component['quantity'];
                }
            }
            $normalizedItems[] = [
                'item_type' => $itemType,
                'name' => $name,
                'quantity' => $quantity,
                'unit_price_usd' => $price,
                'components' => $components,
            ];
        }

        foreach ($productRequirements as $requirement) {
            $available = availableProductStock($pdo, $requirement['name']);
            if ($available + 0.0000001 < $requirement['quantity']) {
                throw new ApiException('No hay cantidad disponible suficiente de ' . $requirement['name'] . '. Cantidad disponible: ' . $available . '.');
            }
        }

        $insertProduct = $pdo->prepare('INSERT INTO sale_products(sale_id, product_name, quantity, unit_price_usd) VALUES (?, ?, ?, ?)');
        $insertCombo = $pdo->prepare('INSERT INTO sale_combos(sale_id, combo_name, quantity, unit_price_usd) VALUES (?, ?, ?, ?)');
        $insertComponent = $pdo->prepare('INSERT INTO sale_combo_products(sale_combo_id, product_name, quantity) VALUES (?, ?, ?)');
        foreach ($normalizedItems as $item) {
            $isCombo = $item['item_type'] === 'combo';
            if ($isCombo) {
                $insertCombo->execute([$id, $item['name'], $item['quantity'], $item['unit_price_usd']]);
                $saleComboId = (int)$pdo->lastInsertId();
                foreach ($item['components'] as $component) {
                    $insertComponent->execute([$saleComboId, $component['product_name'], $component['quantity']]);
                }
            } else {
                $insertProduct->execute([$id, $item['name'], $item['quantity'], $item['unit_price_usd']]);
            }
        }

        $totalUsd = array_sum(array_map(static fn(array $item): float => $item['quantity'] * $item['unit_price_usd'], $normalizedItems));
        if ($totalUsd <= 0) {
            throw new ApiException('El total de la venta debe ser mayor que cero para registrar su pago.');
        }
        savePaymentRows($pdo, 'sale', $id, $payments);
        $paid = $pdo->prepare("SELECT COALESCE(SUM(CASE WHEN currency = 'BS' THEN amount / exchange_rate ELSE amount END), 0) FROM sale_payments WHERE sale_id = ?");
        $paid->execute([$id]);
        if (round((float)$paid->fetchColumn(), 2) !== round($totalUsd, 2)) {
            throw new ApiException('La venta debe quedar pagada por completo; la suma de pagos debe ser igual al total.');
        }

        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function saveEntity(PDO $pdo, string $entity, array $data): int|string
{
    switch ($entity) {
        case 'brand':
            return saveBrandName($pdo, $data);
        case 'product_brand':
            return saveProductBrand($pdo, $data);
        case 'exchange_rate':
            return (string)saveExchangeRate($pdo, $data);
        case 'supplier':
            return saveSupplier($pdo, $data);
        case 'product':
            return saveProduct($pdo, $data);
        case 'combo':
            return saveCombo($pdo, $data);
        case 'category':
            return saveCategory($pdo, $data);
        case 'user':
            return saveUser($pdo, $data);
        case 'role':
            return saveRole($pdo, $data);
        case 'purchase':
            return savePurchase($pdo, $data);
        case 'sale':
            return saveSale($pdo, $data);
        case 'fiado':
            return saveFiado($pdo, $data);
        case 'production':
            return saveProduction($pdo, $data);
        case 'recipe':
            return saveRecipe($pdo, $data);
        case 'withdrawal':
            return saveWithdrawal($pdo, $data);
        case 'client':
            $originalNickname = text($data, 'original_nickname', 80, false);
            $nickname = text($data, 'nickname', 80);
            if ($originalNickname !== '') {
                $stmt = $pdo->prepare('UPDATE clients SET nickname = ? WHERE nickname = ?');
                $stmt->execute([$nickname, $originalNickname]);
                if ($stmt->rowCount() === 0) {
                    $exists = $pdo->prepare('SELECT nickname FROM clients WHERE nickname = ?');
                    $exists->execute([$originalNickname]);
                    if (!$exists->fetch()) {
                        throw new ApiException('El cliente ya no existe.', 404);
                    }
                }
                return $nickname;
            }
            $stmt = $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)');
            $stmt->execute([$nickname]);
            return $nickname;
        default:
            throw new ApiException('El tipo de registro solicitado no es válido.', 404);
    }
}

function deleteEntity(PDO $pdo, string $entity, int|string $id, array $data = []): void
{
    if ($entity === 'product_brand') {
        $name = trim((string)$id);
        if ($name === '') {
            throw new ApiException('Selecciona una marca válida.');
        }
        $brand = $pdo->prepare('SELECT name FROM brands WHERE name = ?');
        $brand->execute([$name]);
        $currentName = $brand->fetchColumn();
        if ($currentName === false) {
            throw new ApiException('La marca ya no existe.', 404);
        }
        $pdo->prepare('DELETE FROM brands WHERE name = ?')->execute([$currentName]);
        return;
    }

    if ($entity === 'user') {
        $email = strtolower(trim((string)$id));
        if ($email === '') {
            throw new ApiException('El registro seleccionado no es válido.');
        }
        if (hash_equals(strtolower((string)($_SESSION['user_email'] ?? '')), $email)) {
            throw new ApiException('No puedes eliminar el usuario con el que tienes la sesión abierta.');
        }
        $user = $pdo->prepare('SELECT role_name, is_active FROM users WHERE email = ?');
        $user->execute([$email]);
        $account = $user->fetch();
        if (!$account) {
            throw new ApiException('El registro ya no existe.', 404);
        }
        $activeAdministrators = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role_name = 'Administrador' AND is_active = 1")->fetchColumn();
        if ($account['role_name'] === 'Administrador' && $activeAdministrators <= (int)$account['is_active']) {
            throw new ApiException('Debe quedar al menos un usuario con el rol Administrador activo.', 409);
        }
        $stmt = $pdo->prepare('DELETE FROM users WHERE email = ?');
        $stmt->execute([$email]);
        if ($stmt->rowCount() === 0) {
            throw new ApiException('El registro ya no existe.', 404);
        }
        return;
    }

    if ($entity === 'role') {
        $name = trim((string)$id);
        if ($name === '') {
            throw new ApiException('Selecciona un rol válido.');
        }
        $role = $pdo->prepare('SELECT is_system FROM roles WHERE name = ?');
        $role->execute([$name]);
        $systemRole = $role->fetchColumn();
        if ($systemRole === false) {
            throw new ApiException('El rol ya no existe.', 404);
        }
        if ((int)$systemRole === 1) {
            throw new ApiException('El rol Administrador está protegido y no se puede eliminar.', 409);
        }
        $assigned = $pdo->prepare('SELECT COUNT(*) FROM users WHERE role_name = ?');
        $assigned->execute([$name]);
        if ((int)$assigned->fetchColumn() > 0) {
            throw new ApiException('No puedes eliminar un rol que todavía está asignado a usuarios.', 409);
        }
        $pdo->prepare('DELETE FROM roles WHERE name = ?')->execute([$name]);
        return;
    }

    if ($entity === 'recipe') {
        $productName = trim((string)$id);
        if ($productName === '') {
            throw new ApiException('Selecciona una receta válida.');
        }
        $stmt = $pdo->prepare('DELETE FROM recipes WHERE product_name = ?');
        $stmt->execute([$productName]);
        if ($stmt->rowCount() === 0) {
            throw new ApiException('La receta ya no existe.', 404);
        }
        return;
    }

    if ($entity === 'combo') {
        $comboName = trim((string)$id);
        if ($comboName === '') {
            throw new ApiException('Selecciona un combo válido.');
        }
        $usage = $pdo->prepare('SELECT 1 FROM purchase_combos WHERE combo_name = ? UNION ALL SELECT 1 FROM fiado_combos WHERE combo_name = ? UNION ALL SELECT 1 FROM withdrawal_combos WHERE combo_name = ? UNION ALL SELECT 1 FROM sale_combos WHERE combo_name = ? LIMIT 1');
        $usage->execute([$comboName, $comboName, $comboName, $comboName]);
        if ($usage->fetchColumn() !== false) {
            throw new ApiException('No puedes eliminar un combo que ya forma parte del historial de compras, ventas, fiados o retiros.', 409);
        }
        $stmt = $pdo->prepare('DELETE FROM combos WHERE name = ?');
        $stmt->execute([$comboName]);
        if ($stmt->rowCount() === 0) {
            throw new ApiException('El combo ya no existe.', 404);
        }
        return;
    }

    if ($entity === 'sale') {
        $saleId = (int)$id;
        if ($saleId < 1) {
            throw new ApiException('Selecciona una venta válida.');
        }
        $stmt = $pdo->prepare('DELETE FROM sales WHERE id = ?');
        $stmt->execute([$saleId]);
        if ($stmt->rowCount() === 0) {
            throw new ApiException('La venta ya no existe.', 404);
        }
        return;
    }

    if (in_array($entity, ['supplier', 'client', 'product', 'purchase', 'category'], true)) {
        $id = trim((string)$id);
        if ($id === '') {
            throw new ApiException('El registro seleccionado no es válido.');
        }
    } else {
        $id = (int)$id;
        if ($id < 1) {
            throw new ApiException('El registro seleccionado no es válido.');
        }
    }
    if ($entity === 'supplier') {
        $table = 'suppliers';
    } elseif ($entity === 'client') {
        $table = 'clients';
    } elseif ($entity === 'product') {
        $usage = $pdo->prepare('SELECT 1 FROM purchase_products WHERE product_name = ? UNION ALL SELECT 1 FROM productions WHERE product_name = ? UNION ALL SELECT 1 FROM production_inputs WHERE product_name = ? UNION ALL SELECT 1 FROM recipe_inputs WHERE input_product_name = ? UNION ALL SELECT 1 FROM fiado_products WHERE product_name = ? UNION ALL SELECT 1 FROM withdrawal_products WHERE product_name = ? UNION ALL SELECT 1 FROM combo_products WHERE product_name = ? UNION ALL SELECT 1 FROM fiado_combo_products WHERE product_name = ? UNION ALL SELECT 1 FROM withdrawal_combo_products WHERE product_name = ? UNION ALL SELECT 1 FROM sale_products WHERE product_name = ? UNION ALL SELECT 1 FROM sale_combo_products WHERE product_name = ? LIMIT 1');
        $usage->execute([$id, $id, $id, $id, $id, $id, $id, $id, $id, $id, $id]);
        if ($usage->fetchColumn() !== false) {
            throw new ApiException('No puedes eliminar un producto relacionado con compras, ventas, producciones, recetas, combos, fiados o retiros.', 409);
        }
        $table = 'products';
    } elseif ($entity === 'category') {
        $table = 'categories';
    } elseif ($entity === 'production') {
        $pdo->beginTransaction();
        try {
            $item = $pdo->prepare('SELECT product_name FROM productions WHERE id = ?');
            $item->execute([$id]);
            $productName = (string)$item->fetchColumn();
            if ($productName === '') {
                throw new ApiException('La producción ya no existe.', 404);
            }
            $stmt = $pdo->prepare('DELETE FROM productions WHERE id = ?');
            $stmt->execute([$id]);
            if (availableProductStock($pdo, $productName) < -0.0000001) {
                throw new ApiException('No puedes eliminar esta producción: hay unidades fiadas de ' . $productName . '.');
            }
            $pdo->commit();
            return;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    } elseif ($entity === 'withdrawal') {
        $table = 'withdrawals';
    } elseif ($entity === 'purchase') {
        $pdo->beginTransaction();
        try {
            $items = $pdo->prepare('SELECT product_name FROM purchase_products WHERE purchase_id = ?');
            $items->execute([$id]);
            $productNames = array_map('strval', $items->fetchAll(PDO::FETCH_COLUMN));
            $stmt = $pdo->prepare('DELETE FROM purchases WHERE id = ?');
            $stmt->execute([$id]);
            if ($stmt->rowCount() === 0) {
                throw new ApiException('El registro ya no existe.', 404);
            }
            foreach (array_unique($productNames) as $productName) {
                if (availableProductStock($pdo, $productName) < -0.0000001) {
                    throw new ApiException('No puedes eliminar esta compra: hay unidades fiadas de uno de sus productos.');
                }
            }
            $pdo->commit();
            return;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    } elseif ($entity === 'fiado') {
        $table = 'fiados';
    } else {
        throw new ApiException('El tipo de registro solicitado no es válido.', 404);
    }
    $key = match ($entity) {
        'supplier' => 'rif',
        'client' => 'nickname',
        'product' => 'name',
        'category' => 'name',
        default => 'id',
    };
    $stmt = $pdo->prepare("DELETE FROM {$table} WHERE {$key} = ?");
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) {
        throw new ApiException('El registro ya no existe.', 404);
    }
}

try {
    $pdo = db();
    $action = (string)($_GET['action'] ?? 'data');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($action === 'status' && $method === 'GET') {
        $userCount = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $user = !empty($_SESSION['user_email']) ? publicUser($pdo, (string)$_SESSION['user_email'], $_SESSION['google_profile'] ?? []) : null;
        if (!$user || (int)$user['is_active'] !== 1) {
            unset($_SESSION['user_id'], $_SESSION['user_email'], $_SESSION['google_profile'], $_SESSION['csrf']);
            $user = null;
        }
        $googleNonce = !$user && googleClientId() !== ''
            ? ($_SESSION['google_nonce'] ??= bin2hex(random_bytes(32)))
            : null;
        respond([
            'setup_required' => $userCount === 0,
            'authenticated' => $user !== null,
            'user' => $user,
            'brand_name' => getBrandName($pdo),
            'exchange_rate' => getExchangeRate($pdo),
            'csrf' => $user ? makeCsrf() : null,
            'google_client_id' => googleClientId(),
            'google_nonce' => $googleNonce,
        ]);
    }

    if ($action === 'google_login' && $method === 'POST') {
        $data = input();
        $identity = verifyGoogleCredential((string)($data['credential'] ?? ''), (string)($_SESSION['google_nonce'] ?? ''));
        $userEmail = resolveGoogleUser($pdo, $identity);
        session_regenerate_id(true);
        unset($_SESSION['google_nonce']);
        unset($_SESSION['user_id']);
        $_SESSION['user_email'] = $userEmail;
        $_SESSION['google_profile'] = ['name' => $identity['name'], 'avatar_url' => $identity['avatar_url']];
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        respond(['ok' => true, 'csrf' => $_SESSION['csrf'], 'user' => publicUser($pdo, $userEmail, $_SESSION['google_profile'])]);
    }

    if ($action === 'logout' && $method === 'POST') {
        requireAuth();
        verifyCsrf();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        respond(['ok' => true]);
    }

    requireActiveUser($pdo);
    if ($action === 'backup' && $method === 'GET') {
        requirePermission($pdo, 'settings');
        $contents = json_encode(createDatabaseBackup($pdo), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="bodega-respaldo-' . gmdate('Ymd-His') . '.json"');
        header('Content-Length: ' . strlen($contents));
        echo $contents;
        exit;
    }
    if ($action === 'data' && $method === 'GET') {
        $permissions = userPermissions($pdo, (string)$_SESSION['user_email']);
        $data = filterDashboardData(dashboardData($pdo), $permissions);
        respond(['data' => $data, 'user' => publicUser($pdo, (string)$_SESSION['user_email'], $_SESSION['google_profile'] ?? []), 'brand_name' => getBrandName($pdo), 'exchange_rate' => getExchangeRate($pdo), 'csrf' => makeCsrf()]);
    }
    if ($action === 'product_movements' && $method === 'GET') {
        requirePermission($pdo, 'products');
        $productName = text(['product_id' => $_GET['product_id'] ?? ''], 'product_id', 180);
        respond(['history' => productStockMovements($pdo, $productName)]);
    }
    if ($action === 'fiado_report' && $method === 'GET') {
        requirePermission($pdo, 'fiados');
        respond(['report' => fiadoReceivablesReport($pdo, [
            'from_date' => $_GET['from_date'] ?? null,
            'to_date' => $_GET['to_date'] ?? null,
        ])]);
    }

    if ($method !== 'POST') {
        throw new ApiException('La acción solicitada no existe.', 404);
    }
    verifyCsrf();
    if ($action === 'restore_backup') {
        requirePermission($pdo, 'settings');
        $file = $_FILES['backup'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw new ApiException('Selecciona un archivo de respaldo.');
        }
        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
            || !is_uploaded_file($file['tmp_name'])) {
            throw new ApiException('No se pudo leer el archivo de respaldo.');
        }
        $fileSize = filesize($file['tmp_name']);
        if ($fileSize === false || $fileSize < 2 || $fileSize > 50 * 1024 * 1024) {
            throw new ApiException('El archivo debe tener contenido y pesar como máximo 50 MB.');
        }
        $contents = file_get_contents($file['tmp_name']);
        if (!is_string($contents)) {
            throw new ApiException('No se pudo leer el archivo de respaldo.');
        }
        try {
            $backup = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ApiException('El archivo de respaldo no contiene un JSON válido.');
        }
        if (!is_array($backup)) {
            throw new ApiException('El archivo de respaldo no tiene un formato válido.');
        }
        restoreDatabaseBackup($pdo, $backup);
        respond(['ok' => true]);
    }
    $data = input();
    if ($action === 'user_status') {
        requirePermission($pdo, 'users');
        if (!array_key_exists('is_active', $data) || !in_array($data['is_active'], [0, 1, '0', '1', false, true], true)) {
            throw new ApiException('El estado de la cuenta no es válido.');
        }
        setUserActive($pdo, (string)($data['email'] ?? ''), in_array($data['is_active'], [1, '1', true], true));
        respond(['ok' => true]);
    }
    if ($action === 'combine_fiados') {
        requirePermission($pdo, 'fiados');
        $fiadoId = combineFiados($pdo, $data);
        respond(['ok' => true, 'id' => $fiadoId]);
    }
    if ($action === 'client_fiado_payment') {
        requirePermission($pdo, 'fiados');
        $paymentsAdded = saveClientFiadoPayment($pdo, $data);
        respond(['ok' => true, 'payments' => $paymentsAdded], 201);
    }
    if ($action === 'refresh_bcv_rate') {
        requirePermission($pdo, 'settings');
        $bcv = fetchBcvRate();
        $rate = saveExchangeRate($pdo, ['rate' => $bcv['rate']]);
        respond(['ok' => true, 'exchange_rate' => $rate, 'date' => $bcv['date']]);
    }
    if ($action === 'save') {
        $entity = (string)($_GET['entity'] ?? '');
        $permission = permissionForEntity($entity);
        if ($entity === 'user') {
            $originalEmail = strtolower(trim((string)($data['original_email'] ?? '')));
            $selfProfile = $originalEmail !== ''
                && hash_equals(strtolower((string)$_SESSION['user_email']), $originalEmail)
                && !array_key_exists('role_name', $data);
            if (!$selfProfile) {
                requirePermission($pdo, $permission);
                if ($originalEmail === '' && !array_key_exists('role_name', $data)) {
                    throw new ApiException('Selecciona el rol del nuevo usuario.');
                }
                if (array_key_exists('role_name', $data)) {
                    ensureDelegatedPermissions($pdo, getRolePermissions($pdo, (string)$data['role_name']));
                }
            }
        } else {
            requirePermission($pdo, $permission);
        }
        if ($entity === 'role') {
            ensureDelegatedPermissions($pdo, is_array($data['permissions'] ?? null) ? $data['permissions'] : []);
        }
        if ($entity === 'production' && !empty($data['save_recipe'])) {
            requirePermission($pdo, 'recipes');
        }
        $id = saveEntity($pdo, $entity, $data);
        respond(['ok' => true, 'id' => $id], 201);
    }
    if ($action === 'payment') {
        $entity = (string)($_GET['entity'] ?? '');
        requirePermission($pdo, permissionForEntity($entity));
        $id = savePayment($pdo, $entity, $data);
        respond(['ok' => true, 'id' => $id], 201);
    }
    if ($action === 'payments') {
        $entity = (string)($_GET['entity'] ?? '');
        requirePermission($pdo, permissionForEntity($entity));
        savePaymentBatch($pdo, $entity, $data);
        respond(['ok' => true], 201);
    }
    if ($action === 'delete') {
        $entity = (string)($_GET['entity'] ?? '');
        requirePermission($pdo, permissionForEntity($entity));
        deleteEntity($pdo, $entity, $data['id'] ?? 0, $data);
        respond(['ok' => true]);
    }
    if ($action === 'delete_payment') {
        $entity = (string)($_GET['entity'] ?? '');
        if (!in_array($entity, ['purchase', 'fiado', 'sale'], true)) {
            throw new ApiException('El tipo de pago no es válido.');
        }
        requirePermission($pdo, permissionForEntity($entity));
        deletePayment($pdo, $entity, $data);
        respond(['ok' => true]);
    }

    throw new ApiException('La acción solicitada no existe.', 404);
} catch (ApiException $error) {
    respond(['error' => $error->getMessage()], $error->status);
} catch (PDOException $error) {
    $driverCode = (int)($error->errorInfo[1] ?? 0);
    $message = str_contains($error->getMessage(), 'UNIQUE constraint failed') || $driverCode === 1062
        ? 'Ya existe un registro con ese nombre, correo o identificador.'
        : (str_contains($error->getMessage(), 'FOREIGN KEY constraint failed') || in_array($driverCode, [1451, 1452], true)
            ? 'No se puede eliminar porque este registro está relacionado con otros datos.'
            : 'No se pudo guardar la información. Verifica los datos e inténtalo de nuevo.');
    error_log('Bodega database error: ' . $error->getMessage());
    respond(['error' => $message], 422);
} catch (Throwable $error) {
    error_log('Bodega API error: ' . $error->getMessage());
    respond(['error' => 'Ocurrió un error inesperado. Inténtalo de nuevo.'], 500);
}