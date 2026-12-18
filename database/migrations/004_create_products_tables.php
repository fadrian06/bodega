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
                CREATE TABLE IF NOT EXISTS categories (
                    name VARCHAR(100) NOT NULL,
                    PRIMARY KEY (name)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS brands (
                    name VARCHAR(100) NOT NULL,
                    PRIMARY KEY (name)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS products (
                    code VARCHAR(80) NOT NULL,
                    name VARCHAR(180) NOT NULL,
                    fiado_price_usd DOUBLE NOT NULL DEFAULT 0,
                    sale_price_usd DOUBLE NOT NULL DEFAULT 0,
                    initial_stock DOUBLE NOT NULL DEFAULT 0,
                    category_name VARCHAR(100) NULL,
                    brand_name VARCHAR(100) NULL,
                    presentation VARCHAR(80) NOT NULL DEFAULT '',
                    aliases TEXT NULL,
                    unit VARCHAR(8) NULL DEFAULT NULL,
                    PRIMARY KEY (code),
                    UNIQUE KEY uq_products_product_key (name),
                    KEY idx_products_category_name (category_name),
                    KEY idx_products_brand_name (brand_name),
                    CONSTRAINT fk_products_category FOREIGN KEY (category_name) REFERENCES categories(name) ON UPDATE CASCADE ON DELETE SET NULL,
                    CONSTRAINT fk_products_brand FOREIGN KEY (brand_name) REFERENCES brands(name) ON UPDATE CASCADE ON DELETE SET NULL
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
        } elseif ($driver === 'sqlite') {
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS categories (
                    name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL
                );
                CREATE TABLE IF NOT EXISTS brands (
                    name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL
                );
                CREATE TABLE IF NOT EXISTS products (
                    code TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
                    name TEXT UNIQUE COLLATE NOCASE NOT NULL,
                    fiado_price_usd REAL NOT NULL DEFAULT 0,
                    sale_price_usd REAL NOT NULL DEFAULT 0,
                    initial_stock REAL NOT NULL DEFAULT 0 CHECK(initial_stock >= 0),
                    category_name TEXT REFERENCES categories(name) ON UPDATE CASCADE ON DELETE SET NULL,
                    brand_name TEXT REFERENCES brands(name) ON UPDATE CASCADE ON DELETE SET NULL,
                    presentation TEXT NOT NULL DEFAULT '',
                    aliases TEXT NOT NULL DEFAULT '[]',
                    unit TEXT NULL CHECK(unit IS NULL OR unit IN ('kg', 'l'))
                )
                SQL);
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_products_category_name ON products(category_name)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_products_brand_name ON products(brand_name)');
        } else {
            throw new RuntimeException('El motor de base de datos no es compatible con esta migración.');
        }
    }
};