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
        $purchaseColumns = tableColumns($pdo, 'purchases');
        $purchaseItemColumns = tableColumns($pdo, 'purchase_items');
        $purchasePaymentColumns = tableColumns($pdo, 'purchase_payments');
        if (($purchaseColumns['id']['type'] ?? '') !== 'TEXT' || !isset($purchaseColumns['supplier_rif'])
            || ($purchaseColumns['supplier_rif']['type'] ?? '') !== 'TEXT'
            || isset($purchaseColumns['purchases_supplier_rif'])
            || !isset($purchaseColumns['date']) || !isset($purchaseColumns['time'])
            || isset($purchaseColumns['supplier_id']) || isset($purchaseColumns['purchase_date']) || isset($purchaseColumns['purchase_time'])
            || isset($purchaseColumns['code']) || isset($purchaseColumns['business_id']) || isset($purchaseColumns['created_at'])
            || !isset($purchaseItemColumns['product_name']) || isset($purchaseItemColumns['product_id'])
            || ($purchaseItemColumns['purchase_id']['type'] ?? '') !== 'TEXT'
            || ($purchasePaymentColumns['purchase_id']['type'] ?? '') !== 'TEXT') {
            throw new RuntimeException('El esquema nuevo debe usar las columnas renombradas para compras y artículos.');
        }

        $existingDatabase = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $existingDatabase->exec('PRAGMA foreign_keys = ON');
        $existingDatabase->exec(<<<'SQL'
            CREATE TABLE suppliers (id INTEGER PRIMARY KEY, name TEXT NOT NULL, rif TEXT NOT NULL);
            CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT NOT NULL, price_usd REAL NOT NULL DEFAULT 0);
            CREATE TABLE purchases (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                code TEXT NOT NULL UNIQUE COLLATE NOCASE,
                business_id INTEGER NOT NULL REFERENCES suppliers(id),
                purchase_date TEXT NOT NULL,
                purchase_time TEXT NOT NULL,
                exchange_rate REAL NOT NULL,
                customer_name TEXT NOT NULL,
                vat_usd REAL NOT NULL DEFAULT 0,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE TABLE purchase_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                purchase_id INTEGER NOT NULL REFERENCES purchases(id) ON DELETE CASCADE,
                product_id INTEGER NOT NULL REFERENCES products(id),
                quantity REAL NOT NULL,
                subtotal REAL NOT NULL,
                currency TEXT NOT NULL
            );
            CREATE TABLE purchase_payments (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                purchase_id INTEGER NOT NULL REFERENCES purchases(id) ON DELETE CASCADE,
                amount REAL NOT NULL,
                currency TEXT NOT NULL,
                exchange_rate REAL NOT NULL,
                paid_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            INSERT INTO suppliers(id, name, rif) VALUES (17, 'Proveedor legado', 'J-12345678-9');
            INSERT INTO products(id, name, price_usd) VALUES (19, 'Producto legado', 2.5);
            INSERT INTO purchases(id, code, business_id, purchase_date, purchase_time, exchange_rate, customer_name, vat_usd)
            VALUES (23, 'LEGACY-23', 17, '2026-11-27', '', 50, '', 1);
            INSERT INTO purchases(id, code, business_id, purchase_date, purchase_time, exchange_rate, customer_name, vat_usd)
            VALUES (24, 'COMPRA-000024', 17, '2026-11-27', '', 50, '', 0);
            INSERT INTO purchase_items(id, purchase_id, product_id, quantity, subtotal, currency)
            VALUES (29, 23, 19, 3, 7.5, 'USD');
            INSERT INTO purchase_payments(id, purchase_id, amount, currency, exchange_rate)
            VALUES (31, 23, 2, 'USD', 50);
            SQL);

        migratePurchasesSchema($existingDatabase);
        migrateGeneratedPurchaseCodes($existingDatabase);
        migrateRenamedColumns($existingDatabase);
        $legacyPurchase = $existingDatabase->query('SELECT id, supplier_rif, date, vat_usd FROM purchases')->fetch();
        $migratedColumns = tableColumns($existingDatabase, 'purchases');
        if (($legacyPurchase['id'] ?? '') !== 'LEGACY-23' || (int)($legacyPurchase['supplier_rif'] ?? 0) !== 17
            || ($legacyPurchase['date'] ?? '') !== '2026-11-27' || (float)($legacyPurchase['vat_usd'] ?? 0) !== 1.0
            || (string)$existingDatabase->query('SELECT id FROM purchases WHERE rowid = 24')->fetchColumn() !== '000024'
            || isset($migratedColumns['code']) || isset($migratedColumns['business_id']) || isset($migratedColumns['created_at'])
            || isset($migratedColumns['supplier_id']) || isset($migratedColumns['purchases_supplier_rif'])
            || (string)$existingDatabase->query('SELECT purchase_id FROM purchase_items WHERE id = 29')->fetchColumn() !== 'LEGACY-23'
            || (string)$existingDatabase->query('SELECT purchase_id FROM purchase_payments WHERE id = 31')->fetchColumn() !== 'LEGACY-23') {
            throw new RuntimeException('La migración debe conservar los datos de compras, artículos y pagos.');
        }
        $existingDatabase->exec("UPDATE purchases SET id = 'LEGACY-UPDATED' WHERE id = 'LEGACY-23'");
        if ((string)$existingDatabase->query('SELECT purchase_id FROM purchase_items WHERE id = 29')->fetchColumn() !== 'LEGACY-UPDATED'
            || (string)$existingDatabase->query('SELECT purchase_id FROM purchase_payments WHERE id = 31')->fetchColumn() !== 'LEGACY-UPDATED'
            || $existingDatabase->query('PRAGMA foreign_key_check')->fetchAll()) {
            throw new RuntimeException('Al editar el ID deben actualizarse las referencias de artículos y pagos.');
        }

        $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)')->execute(['Proveedor actual', 'J-98765432-1']);
        $supplierRif = 'J-98765432-1';
        $purchaseId = savePurchase($pdo, [
            'id' => 'FACT-100',
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => 'Artículo de prueba',
                'price_usd' => '4',
                'quantity' => '3',
                'subtotal' => '6',
                'currency' => 'USD',
            ]],
        ]);
        savePayment($pdo, 'purchase', [
            'purchase_id' => $purchaseId,
            'amount' => '2',
            'currency' => 'USD',
            'exchange_rate' => '',
        ]);
        savePurchase($pdo, [
            'original_id' => $purchaseId,
            'id' => 'FACT-101',
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => 'Artículo de prueba',
                'price_usd' => '4',
                'quantity' => '3',
                'subtotal' => '6',
                'currency' => 'USD',
            ]],
        ]);
        if ((string)$pdo->query('SELECT purchase_id FROM purchase_items')->fetchColumn() !== 'FACT-101'
            || (string)$pdo->query('SELECT purchase_id FROM purchase_payments')->fetchColumn() !== 'FACT-101') {
            throw new RuntimeException('El guardado debe mantener artículos y pagos vinculados al ID editado.');
        }

        $generatedId = savePurchase($pdo, [
            'supplier_id' => $supplierRif,
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => 'Artículo de prueba',
                'price_usd' => '4',
                'quantity' => '1',
                'subtotal' => '2',
                'currency' => 'USD',
            ]],
        ]);
        if (!preg_match('/^\d{6}(?:-\d+)?$/', $generatedId)) {
            throw new RuntimeException('Las compras sin ID deben recibir un identificador automático.');
        }

        fwrite(STDOUT, "purchases-schema-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';