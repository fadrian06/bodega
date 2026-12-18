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
                CREATE TABLE IF NOT EXISTS users (
                    email VARCHAR(180) NOT NULL,
                    role_name VARCHAR(80) NULL,
                    is_active TINYINT(1) NOT NULL DEFAULT 1,
                    PRIMARY KEY (email),
                    KEY idx_users_role_name (role_name),
                    CONSTRAINT fk_users_role FOREIGN KEY (role_name) REFERENCES roles(name) ON UPDATE CASCADE ON DELETE RESTRICT
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
        } elseif ($driver === 'sqlite') {
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS users (
                    email TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
                    role_name TEXT NULL REFERENCES roles(name) ON UPDATE CASCADE ON DELETE RESTRICT,
                    is_active INTEGER NOT NULL DEFAULT 1 CHECK(is_active IN (0, 1))
                )
                SQL);
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_users_role_name ON users(role_name)');
        } else {
            throw new RuntimeException('El motor de base de datos no es compatible con esta migración.');
        }
    }
};