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
        } elseif ($driver === 'sqlite') {
            $pdo->exec(<<<'SQL'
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
        } else {
            throw new RuntimeException('El motor de base de datos no es compatible con esta migración.');
        }
    }
};