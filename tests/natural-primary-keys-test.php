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
        foreach (['suppliers' => 'rif', 'clients' => 'nickname', 'products' => 'name'] as $table => $key) {
            $columns = tableColumns($pdo, $table);
            if (isset($columns['id']) || ($columns[$key]['type'] ?? '') !== 'TEXT' || (int)($columns[$key]['pk'] ?? 0) !== 1) {
                throw new RuntimeException("{$table} debe usar {$key} como clave primaria textual y no tener id.");
            }
        }

        $legacy = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $legacy->exec('PRAGMA foreign_keys = ON');
        $legacy->exec(<<<'SQL'
            CREATE TABLE suppliers (id INTEGER PRIMARY KEY, name TEXT NOT NULL, rif TEXT NOT NULL);
            CREATE TABLE clients (id INTEGER PRIMARY KEY, nickname TEXT NOT NULL UNIQUE COLLATE NOCASE);
            CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT NOT NULL UNIQUE COLLATE NOCASE, price_usd REAL NOT NULL DEFAULT 0);
            CREATE TABLE purchases (
                id TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
                supplier_id INTEGER NOT NULL REFERENCES suppliers(id),
                purchase_date TEXT NOT NULL,
                purchase_time TEXT NOT NULL,
                exchange_rate REAL NOT NULL,
                customer_name TEXT NOT NULL,
                vat_usd REAL NOT NULL DEFAULT 0
            );
            CREATE TABLE purchase_items (
                id INTEGER PRIMARY KEY,
                purchase_id TEXT NOT NULL REFERENCES purchases(id) ON UPDATE CASCADE ON DELETE CASCADE,
                product_id INTEGER NOT NULL REFERENCES products(id),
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
                client_id INTEGER NOT NULL REFERENCES clients(id),
                fiado_date TEXT NOT NULL,
                note TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE fiado_items (
                id INTEGER PRIMARY KEY,
                fiado_id INTEGER NOT NULL REFERENCES fiados(id) ON DELETE CASCADE,
                product_id INTEGER NOT NULL REFERENCES products(id),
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
                product_id INTEGER NOT NULL REFERENCES products(id),
                production_date TEXT NOT NULL,
                quantity REAL NOT NULL,
                cost_amount REAL NOT NULL,
                currency TEXT NOT NULL,
                exchange_rate REAL NOT NULL DEFAULT 0,
                note TEXT NOT NULL DEFAULT '',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            INSERT INTO suppliers(id, name, rif) VALUES (17, 'Proveedor legado', 'J-12345678-9');
            INSERT INTO clients(id, nickname) VALUES (18, 'Cliente legado');
            INSERT INTO products(id, name, price_usd) VALUES (19, 'Queso', 2.5);
            INSERT INTO purchases(id, supplier_id, purchase_date, purchase_time, exchange_rate, customer_name, vat_usd)
            VALUES ('COMPRA-LEGACY', 17, '2026-11-27', '', 50, '', 1);
            INSERT INTO purchase_items(id, purchase_id, product_id, quantity, subtotal, currency)
            VALUES (29, 'COMPRA-LEGACY', 19, 3, 7.5, 'USD');
            INSERT INTO purchase_payments(id, purchase_id, amount, currency, exchange_rate)
            VALUES (31, 'COMPRA-LEGACY', 2, 'USD', 50);
            INSERT INTO fiados(id, client_id, fiado_date, note) VALUES (37, 18, '2026-11-27', 'nota');
            INSERT INTO fiado_items(id, fiado_id, product_id, quantity, unit_price_usd)
            VALUES (41, 37, 19, 1, 3);
            INSERT INTO fiado_payments(id, fiado_id, amount, currency, exchange_rate)
            VALUES (43, 37, 1, 'USD', 50);
            INSERT INTO productions(id, product_id, production_date, quantity, cost_amount, currency, note)
            VALUES (47, 19, '2026-11-26', 2, 4, 'USD', 'lote');
            SQL);

        migrateNaturalPrimaryKeys($legacy);
        $supplierColumns = tableColumns($legacy, 'suppliers');
        $clientColumns = tableColumns($legacy, 'clients');
        $productColumns = tableColumns($legacy, 'products');
        $foreignKeys = $legacy->query('PRAGMA foreign_key_check')->fetchAll();
        $references = [
            (string)$legacy->query('SELECT supplier_id FROM purchases WHERE id = "COMPRA-LEGACY"')->fetchColumn(),
            (string)$legacy->query('SELECT product_id FROM purchase_items WHERE id = 29')->fetchColumn(),
            (string)$legacy->query('SELECT client_id FROM fiados WHERE id = 37')->fetchColumn(),
            (string)$legacy->query('SELECT product_id FROM fiado_items WHERE id = 41')->fetchColumn(),
            (string)$legacy->query('SELECT product_id FROM productions WHERE id = 47')->fetchColumn(),
        ];
        if (isset($supplierColumns['id']) || isset($clientColumns['id']) || isset($productColumns['id'])
            || ($supplierColumns['rif']['pk'] ?? 0) != 1 || ($clientColumns['nickname']['pk'] ?? 0) != 1 || ($productColumns['name']['pk'] ?? 0) != 1
            || $references !== ['J-12345678-9', 'Queso', 'Cliente legado', 'Queso', 'Queso']
            || (int)$legacy->query('SELECT COUNT(*) FROM purchase_payments WHERE id = 31')->fetchColumn() !== 1
            || (int)$legacy->query('SELECT COUNT(*) FROM fiado_payments WHERE id = 43')->fetchColumn() !== 1
            || $foreignKeys) {
            throw new RuntimeException('La migración debe preservar las filas y convertir las relaciones a claves naturales.');
        }

        $legacy->exec("UPDATE suppliers SET rif = 'J-87654321-0' WHERE rif = 'J-12345678-9'");
        $legacy->exec("UPDATE clients SET nickname = 'Cliente actualizado' WHERE nickname = 'Cliente legado'");
        $legacy->exec("UPDATE products SET name = 'Queso fresco' WHERE name = 'Queso'");
        if ((string)$legacy->query('SELECT supplier_id FROM purchases')->fetchColumn() !== 'J-87654321-0'
            || (string)$legacy->query('SELECT client_id FROM fiados')->fetchColumn() !== 'Cliente actualizado'
            || (string)$legacy->query('SELECT product_id FROM purchase_items')->fetchColumn() !== 'Queso fresco'
            || (string)$legacy->query('SELECT product_id FROM fiado_items')->fetchColumn() !== 'Queso fresco'
            || (string)$legacy->query('SELECT product_id FROM productions')->fetchColumn() !== 'Queso fresco'
            || $legacy->query('PRAGMA foreign_key_check')->fetchAll()) {
            throw new RuntimeException('Los cambios de clave natural deben propagarse en cascada.');
        }

        $duplicateRif = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $duplicateRif->exec('PRAGMA foreign_keys = ON');
        $duplicateRif->exec(<<<'SQL'
            CREATE TABLE suppliers (id INTEGER PRIMARY KEY, name TEXT NOT NULL, rif TEXT NOT NULL);
            CREATE TABLE clients (id INTEGER PRIMARY KEY, nickname TEXT NOT NULL UNIQUE COLLATE NOCASE);
            CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT NOT NULL UNIQUE COLLATE NOCASE, price_usd REAL NOT NULL DEFAULT 0);
            CREATE TABLE purchases (id TEXT PRIMARY KEY, supplier_id INTEGER NOT NULL REFERENCES suppliers(id), purchase_date TEXT NOT NULL, purchase_time TEXT NOT NULL, exchange_rate REAL NOT NULL, customer_name TEXT NOT NULL, vat_usd REAL NOT NULL DEFAULT 0);
            CREATE TABLE purchase_items (id INTEGER PRIMARY KEY, purchase_id TEXT NOT NULL REFERENCES purchases(id), product_id INTEGER NOT NULL REFERENCES products(id), quantity REAL NOT NULL, subtotal REAL NOT NULL, currency TEXT NOT NULL);
            CREATE TABLE purchase_payments (id INTEGER PRIMARY KEY, purchase_id TEXT NOT NULL REFERENCES purchases(id), amount REAL NOT NULL, currency TEXT NOT NULL, exchange_rate REAL NOT NULL, paid_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
            CREATE TABLE fiados (id INTEGER PRIMARY KEY, client_id INTEGER NOT NULL REFERENCES clients(id), fiado_date TEXT NOT NULL, note TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
            CREATE TABLE fiado_items (id INTEGER PRIMARY KEY, fiado_id INTEGER NOT NULL REFERENCES fiados(id), product_id INTEGER NOT NULL REFERENCES products(id), quantity REAL NOT NULL, unit_price_usd REAL NOT NULL);
            CREATE TABLE fiado_payments (id INTEGER PRIMARY KEY, fiado_id INTEGER NOT NULL REFERENCES fiados(id), amount REAL NOT NULL, currency TEXT NOT NULL, exchange_rate REAL NOT NULL, paid_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
            CREATE TABLE productions (id INTEGER PRIMARY KEY, product_id INTEGER NOT NULL REFERENCES products(id), production_date TEXT NOT NULL, quantity REAL NOT NULL, cost_amount REAL NOT NULL, currency TEXT NOT NULL, exchange_rate REAL NOT NULL DEFAULT 0, note TEXT NOT NULL DEFAULT '', created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP);
            INSERT INTO suppliers(id, name, rif) VALUES (1, 'A', 'DUPLICADO'), (2, 'B', 'duplicado');
            SQL);
        try {
            migrateNaturalPrimaryKeys($duplicateRif);
            throw new RuntimeException('La migración aceptó RIF duplicados.');
        } catch (RuntimeException $error) {
            if (!str_contains($error->getMessage(), 'valores duplicados')) {
                throw $error;
            }
        }
        if ((int)$duplicateRif->query('SELECT COUNT(*) FROM suppliers')->fetchColumn() !== 2
            || (int)(tableColumns($duplicateRif, 'suppliers')['rif']['pk'] ?? 0) !== 0) {
            throw new RuntimeException('Un conflicto de RIF debe detener la migración sin modificar los datos.');
        }

        fwrite(STDOUT, "natural-primary-keys-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';