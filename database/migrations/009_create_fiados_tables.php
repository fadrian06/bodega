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
                CREATE TABLE IF NOT EXISTS fiados (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    client_nickname VARCHAR(80) NOT NULL,
                    date DATE NOT NULL,
                    PRIMARY KEY (id),
                    KEY idx_fiados_date (date),
                    CONSTRAINT fk_fiados_client FOREIGN KEY (client_nickname) REFERENCES clients(nickname) ON UPDATE CASCADE ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
            $pdo->exec(<<<'SQL'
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
                SQL);
            $pdo->exec(<<<'SQL'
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
                SQL);
            $pdo->exec(<<<'SQL'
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
                SQL);
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS fiado_combo_products (
                    fiado_combo_item_id BIGINT UNSIGNED NOT NULL,
                    product_name VARCHAR(180) NOT NULL,
                    quantity DOUBLE NOT NULL,
                    PRIMARY KEY (fiado_combo_item_id, product_name),
                    KEY idx_fiado_combo_products_product (product_name),
                    CONSTRAINT fk_fiado_combo_products_item FOREIGN KEY (fiado_combo_item_id) REFERENCES fiado_combos(id) ON DELETE CASCADE,
                    CONSTRAINT fk_fiado_combo_products_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
        } elseif ($driver === 'sqlite') {
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS fiados (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    client_nickname TEXT NOT NULL REFERENCES clients(nickname) ON UPDATE CASCADE ON DELETE RESTRICT,
                    date TEXT NOT NULL
                );
                CREATE INDEX IF NOT EXISTS idx_fiados_date ON fiados(date);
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
        } else {
            throw new RuntimeException('El motor de base de datos no es compatible con esta migración.');
        }
    }
};