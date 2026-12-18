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
                CREATE TABLE IF NOT EXISTS suppliers (
                    rif VARCHAR(40) NOT NULL,
                    name VARCHAR(180) NOT NULL,
                    PRIMARY KEY (rif)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
        } elseif ($driver === 'sqlite') {
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS suppliers (
                    rif TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
                    name TEXT NOT NULL
                )
                SQL);
        } else {
            throw new RuntimeException('El motor de base de datos no es compatible con esta migración.');
        }
    }
};