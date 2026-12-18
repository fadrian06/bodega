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
                CREATE TABLE IF NOT EXISTS combos (
                    name VARCHAR(180) NOT NULL,
                    sale_price_usd DOUBLE NOT NULL DEFAULT 0,
                    fiado_price_usd DOUBLE NOT NULL DEFAULT 0,
                    available_to_customers TINYINT(1) NOT NULL DEFAULT 1,
                    PRIMARY KEY (name)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS combo_products (
                    combo_name VARCHAR(180) NOT NULL,
                    product_name VARCHAR(180) NOT NULL,
                    quantity DOUBLE NOT NULL,
                    PRIMARY KEY (combo_name, product_name),
                    KEY idx_combo_products_product (product_name),
                    CONSTRAINT fk_combo_products_combo FOREIGN KEY (combo_name) REFERENCES combos(name) ON UPDATE CASCADE ON DELETE CASCADE,
                    CONSTRAINT fk_combo_products_product FOREIGN KEY (product_name) REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
        } elseif ($driver === 'sqlite') {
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
                SQL);
        } else {
            throw new RuntimeException('El motor de base de datos no es compatible con esta migración.');
        }
    }
};