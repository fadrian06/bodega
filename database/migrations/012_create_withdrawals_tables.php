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
                SQL);
            $pdo->exec(<<<'SQL'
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
                SQL);
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS withdrawal_combo_products (
                    withdrawal_combo_id BIGINT UNSIGNED NOT NULL,
                    product_name VARCHAR(180) NOT NULL,
                    quantity DOUBLE NOT NULL,
                    PRIMARY KEY (withdrawal_combo_id, product_name),
                    KEY idx_withdrawal_combo_products_product (product_name),
                    CONSTRAINT fk_withdrawal_combo_products_combo FOREIGN KEY (withdrawal_combo_id) REFERENCES withdrawal_combos(id) ON DELETE CASCADE,
                    CONSTRAINT fk_withdrawal_combo_products_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
            $pdo->exec(<<<'SQL'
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
                SQL);
        } elseif ($driver === 'sqlite') {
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
        } else {
            throw new RuntimeException('El motor de base de datos no es compatible con esta migración.');
        }
    }
};