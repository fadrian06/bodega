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
                SQL);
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
        } elseif ($driver === 'sqlite') {
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS productions (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
                    date TEXT NOT NULL,
                    quantity REAL NOT NULL
                );
                CREATE INDEX IF NOT EXISTS idx_productions_date ON productions(date);
                CREATE INDEX IF NOT EXISTS idx_productions_product ON productions(product_name);
                CREATE TABLE IF NOT EXISTS production_inputs (
                    production_id INTEGER NOT NULL REFERENCES productions(id) ON DELETE CASCADE,
                    product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT,
                    quantity REAL NOT NULL CHECK(quantity > 0),
                    unit_cost_usd REAL NOT NULL DEFAULT 0,
                    PRIMARY KEY (production_id, product_name)
                );
                CREATE INDEX IF NOT EXISTS idx_production_inputs_product ON production_inputs(product_name);
                SQL);
        } else {
            throw new RuntimeException('El motor de base de datos no es compatible con esta migración.');
        }
    }
};