<?php
declare(strict_types=1);

use App\Migration;

return new readonly class implements Migration {
    #[Override]
    public function up(PDO $pdo): void
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'mysql') {
            $pdo->exec(<<<'SQL'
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
                SQL);
            $pdo->exec(<<<'SQL'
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
                SQL);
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
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS purchase_products (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    purchase_id VARCHAR(60) NOT NULL,
                    product_name VARCHAR(180) NOT NULL,
                    quantity DOUBLE NOT NULL,
                    subtotal DOUBLE NOT NULL,
                    currency VARCHAR(3) NOT NULL,
                    purchase_combo_id BIGINT UNSIGNED NULL,
                    PRIMARY KEY (id),
                    KEY idx_purchase_products_purchase (purchase_id),
                    KEY idx_purchase_products_purchase_combo (purchase_combo_id),
                    CONSTRAINT fk_purchase_products_purchase FOREIGN KEY (purchase_id) REFERENCES purchases(id) ON UPDATE CASCADE ON DELETE CASCADE,
                    CONSTRAINT fk_purchase_products_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
                    CONSTRAINT fk_purchase_products_purchase_combo FOREIGN KEY (purchase_combo_id) REFERENCES purchase_combos(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
        } elseif ($driver === 'sqlite') {
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS purchases (
                    id TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
                    supplier_rif TEXT NOT NULL REFERENCES suppliers(rif) ON UPDATE CASCADE ON DELETE RESTRICT,
                    date TEXT NOT NULL,
                    time TEXT NOT NULL,
                    exchange_rate REAL NOT NULL,
                    customer_name TEXT NOT NULL,
                    vat_usd REAL NOT NULL DEFAULT 0
                );
                CREATE TABLE IF NOT EXISTS purchase_payments (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    purchase_id TEXT NOT NULL REFERENCES purchases(id) ON UPDATE CASCADE ON DELETE CASCADE,
                    amount REAL NOT NULL,
                    currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS')),
                    exchange_rate REAL NOT NULL,
                    paid_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                );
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
                CREATE TABLE IF NOT EXISTS purchase_products (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    purchase_id TEXT NOT NULL REFERENCES purchases(id) ON UPDATE CASCADE ON DELETE CASCADE,
                    product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
                    quantity REAL NOT NULL,
                    subtotal REAL NOT NULL,
                    currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS')),
                    purchase_combo_id INTEGER NULL REFERENCES purchase_combos(id) ON DELETE CASCADE
                );
                CREATE INDEX IF NOT EXISTS idx_purchases_date ON purchases(date);
                CREATE INDEX IF NOT EXISTS idx_purchase_products_purchase ON purchase_products(purchase_id);
                CREATE INDEX IF NOT EXISTS idx_purchase_products_purchase_combo ON purchase_products(purchase_combo_id);
                SQL);
        } else {
            throw new RuntimeException('El motor de base de datos no es compatible con esta migración.');
        }
    }
};