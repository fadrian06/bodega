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
                CREATE TABLE IF NOT EXISTS clients (
                    nickname VARCHAR(80) NOT NULL,
                    pricing_mode VARCHAR(16) NOT NULL DEFAULT 'normal',
                    PRIMARY KEY (nickname)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
        } elseif ($driver === 'sqlite') {
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS clients (
                    nickname TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
                    pricing_mode TEXT NOT NULL DEFAULT 'normal'
                )
                SQL);
        } else {
            throw new RuntimeException('El motor de base de datos no es compatible con esta migración.');
        }
    }
};