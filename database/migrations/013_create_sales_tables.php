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
                CREATE TABLE IF NOT EXISTS sales (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    date DATE NOT NULL,
                    client_nickname VARCHAR(80) NULL,
                    PRIMARY KEY (id),
                    KEY idx_sales_date (date),
                    KEY idx_sales_client (client_nickname),
                    CONSTRAINT fk_sales_client FOREIGN KEY (client_nickname) REFERENCES clients(nickname) ON UPDATE CASCADE ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
            $pdo->exec(<<<'SQL'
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
                SQL);
            $pdo->exec(<<<'SQL'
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
                SQL);
            $pdo->exec(<<<'SQL'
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
                SQL);
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS sale_combo_products (
                    sale_combo_id BIGINT UNSIGNED NOT NULL,
                    product_name VARCHAR(180) NOT NULL,
                    quantity DOUBLE NOT NULL,
                    PRIMARY KEY (sale_combo_id, product_name),
                    KEY idx_sale_combo_products_product (product_name),
                    CONSTRAINT fk_sale_combo_products_combo FOREIGN KEY (sale_combo_id) REFERENCES sale_combos(id) ON DELETE CASCADE,
                    CONSTRAINT fk_sale_combo_products_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
        } elseif ($driver === 'sqlite') {
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS sales (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    date TEXT NOT NULL,
                    client_nickname TEXT NULL REFERENCES clients(nickname) ON UPDATE CASCADE ON DELETE RESTRICT
                );
                CREATE INDEX IF NOT EXISTS idx_sales_date ON sales(date);
                CREATE INDEX IF NOT EXISTS idx_sales_client ON sales(client_nickname);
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
        } else {
            throw new RuntimeException('El motor de base de datos no es compatible con esta migración.');
        }
    }
};