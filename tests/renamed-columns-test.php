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
        $expectedColumns = [
            'purchases' => ['supplier_rif', 'date', 'time'],
            'purchase_items' => ['product_name'],
            'fiados' => ['client_nickname', 'date'],
            'fiado_items' => ['product_name', 'product_price_usd'],
            'productions' => ['product_name', 'date', 'cost'],
        ];
        $removedColumns = [
            'purchases' => ['supplier_id', 'purchases_supplier_rif', 'purchase_date', 'purchase_time'],
            'purchase_items' => ['product_id'],
            'fiados' => ['client_id', 'fiado_date', 'note', 'created_at'],
            'fiado_items' => ['product_id', 'unit_price_usd'],
            'productions' => ['product_id', 'production_date', 'cost_amount', 'note', 'created_at'],
        ];
        foreach ($expectedColumns as $table => $columns) {
            $actual = tableColumns($pdo, $table);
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

        $legacy = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $legacy->exec('PRAGMA foreign_keys = ON');
        $legacy->exec(<<<'SQL'
            CREATE TABLE suppliers (rif TEXT PRIMARY KEY COLLATE NOCASE NOT NULL, name TEXT NOT NULL);
            CREATE TABLE clients (nickname TEXT PRIMARY KEY COLLATE NOCASE NOT NULL);
            CREATE TABLE products (name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL, price_usd REAL NOT NULL DEFAULT 0);
            CREATE TABLE purchases (
                id TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
                purchases_supplier_rif TEXT NOT NULL REFERENCES suppliers(rif) ON UPDATE CASCADE ON DELETE RESTRICT,
                purchase_date TEXT NOT NULL,
                purchase_time TEXT NOT NULL,
                exchange_rate REAL NOT NULL,
                customer_name TEXT NOT NULL,
                vat_usd REAL NOT NULL DEFAULT 0
            );
            CREATE TABLE purchase_items (
                id INTEGER PRIMARY KEY,
                purchase_id TEXT NOT NULL REFERENCES purchases(id) ON UPDATE CASCADE ON DELETE CASCADE,
                product_id TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
                quantity REAL NOT NULL,
                subtotal REAL NOT NULL,
                currency TEXT NOT NULL
            );
            CREATE TABLE purchase_payments (
                id INTEGER PRIMARY KEY,
                purchase_id TEXT NOT NULL REFERENCES purchases(id) ON UPDATE CASCADE ON DELETE CASCADE,
                amount REAL NOT NULL,
                currency TEXT NOT NULL,
                exchange_rate REAL NOT NULL,
                paid_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE fiados (
                id INTEGER PRIMARY KEY,
                client_id TEXT NOT NULL REFERENCES clients(nickname) ON UPDATE CASCADE ON DELETE RESTRICT,
                fiado_date TEXT NOT NULL,
                note TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE fiado_items (
                id INTEGER PRIMARY KEY,
                fiado_id INTEGER NOT NULL REFERENCES fiados(id) ON DELETE CASCADE,
                product_id TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
                quantity REAL NOT NULL,
                unit_price_usd REAL NOT NULL
            );
            CREATE TABLE fiado_payments (
                id INTEGER PRIMARY KEY,
                fiado_id INTEGER NOT NULL REFERENCES fiados(id) ON DELETE CASCADE,
                amount REAL NOT NULL,
                currency TEXT NOT NULL,
                exchange_rate REAL NOT NULL,
                paid_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE productions (
                id INTEGER PRIMARY KEY,
                product_id TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
                production_date TEXT NOT NULL,
                quantity REAL NOT NULL,
                cost_amount REAL NOT NULL,
                currency TEXT NOT NULL,
                exchange_rate REAL NOT NULL DEFAULT 0,
                note TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            INSERT INTO suppliers(rif, name) VALUES ('J-12345678-9', 'Proveedor de prueba');
            INSERT INTO clients(nickname) VALUES ('Cliente de prueba');
            INSERT INTO products(name, price_usd) VALUES ('Queso', 2.5);
            INSERT INTO purchases(id, purchases_supplier_rif, purchase_date, purchase_time, exchange_rate, customer_name, vat_usd)
            VALUES ('COMPRA-PRUEBA', 'J-12345678-9', '2026-11-27', '10:30', 50, 'Usuario', 1);
            INSERT INTO purchase_items(id, purchase_id, product_id, quantity, subtotal, currency)
            VALUES (11, 'COMPRA-PRUEBA', 'Queso', 3, 7.5, 'USD');
            INSERT INTO purchase_payments(id, purchase_id, amount, currency, exchange_rate)
            VALUES (12, 'COMPRA-PRUEBA', 2, 'USD', 50);
            INSERT INTO fiados(id, client_id, fiado_date, note, created_at)
            VALUES (13, 'Cliente de prueba', '2026-11-26', 'nota antigua', '2026-11-26 12:00:00');
            INSERT INTO fiado_items(id, fiado_id, product_id, quantity, unit_price_usd)
            VALUES (14, 13, 'Queso', 1, 3.25);
            INSERT INTO fiado_payments(id, fiado_id, amount, currency, exchange_rate)
            VALUES (15, 13, 1, 'USD', 50);
            INSERT INTO productions(id, product_id, production_date, quantity, cost_amount, currency, exchange_rate, note, created_at)
            VALUES (16, 'Queso', '2026-11-25', 2, 4, 'USD', 50, 'lote antiguo', '2026-11-25 12:00:00');
            SQL);

        migrateRenamedColumns($legacy);
        $purchase = $legacy->query('SELECT * FROM purchases WHERE id = "COMPRA-PRUEBA"')->fetch();
        $purchaseItem = $legacy->query('SELECT * FROM purchase_items WHERE id = 11')->fetch();
        $fiado = $legacy->query('SELECT * FROM fiados WHERE id = 13')->fetch();
        $fiadoItem = $legacy->query('SELECT * FROM fiado_items WHERE id = 14')->fetch();
        $production = $legacy->query('SELECT * FROM productions WHERE id = 16')->fetch();
        if ($purchase['supplier_rif'] !== 'J-12345678-9' || $purchase['date'] !== '2026-11-27' || $purchase['time'] !== '10:30'
            || $purchaseItem['product_name'] !== 'Queso' || (float)$purchaseItem['subtotal'] !== 7.5
            || $fiado['client_nickname'] !== 'Cliente de prueba' || $fiado['date'] !== '2026-11-26'
            || $fiadoItem['product_name'] !== 'Queso' || (float)$fiadoItem['product_price_usd'] !== 3.25
            || $production['product_name'] !== 'Queso' || $production['date'] !== '2026-11-25' || (float)$production['cost'] !== 4.0
            || (int)$legacy->query('SELECT COUNT(*) FROM purchase_payments WHERE id = 12')->fetchColumn() !== 1
            || (int)$legacy->query('SELECT COUNT(*) FROM fiado_payments WHERE id = 15')->fetchColumn() !== 1
            || $legacy->query('PRAGMA foreign_key_check')->fetchAll()) {
            throw new RuntimeException('La migración debe preservar valores, pagos y relaciones de las tablas renombradas.');
        }

        $legacy->exec("UPDATE suppliers SET rif = 'J-87654321-0' WHERE rif = 'J-12345678-9'");
        $legacy->exec("UPDATE clients SET nickname = 'Cliente actualizado' WHERE nickname = 'Cliente de prueba'");
        $legacy->exec("UPDATE products SET name = 'Queso fresco' WHERE name = 'Queso'");
        if ((string)$legacy->query('SELECT supplier_rif FROM purchases')->fetchColumn() !== 'J-87654321-0'
            || (string)$legacy->query('SELECT client_nickname FROM fiados')->fetchColumn() !== 'Cliente actualizado'
            || (string)$legacy->query('SELECT product_name FROM purchase_items')->fetchColumn() !== 'Queso fresco'
            || (string)$legacy->query('SELECT product_name FROM fiado_items')->fetchColumn() !== 'Queso fresco'
            || (string)$legacy->query('SELECT product_name FROM productions')->fetchColumn() !== 'Queso fresco'
            || $legacy->query('PRAGMA foreign_key_check')->fetchAll()) {
            throw new RuntimeException('Las claves foráneas deben seguir propagando los cambios de identificadores.');
        }

        fwrite(STDOUT, "renamed-columns-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';