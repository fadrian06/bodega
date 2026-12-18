<?php
declare(strict_types=1);

use App\ApiException;
use App\Migration;

return new readonly class implements Migration {
    #[Override]
    public function up(PDO $pdo): void
    {
        $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'mysql') {
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS settings (
                    name VARCHAR(64) NOT NULL,
                    `value` VARCHAR(255) NOT NULL,
                    PRIMARY KEY (name)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
            $insertSetting = $pdo->prepare('INSERT IGNORE INTO settings(name, value) VALUES (?, ?)');
        } elseif ($driver === 'sqlite') {
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS settings (
                    name TEXT PRIMARY KEY NOT NULL,
                    `value` TEXT NOT NULL
                )
                SQL);
            $insertSetting = $pdo->prepare('INSERT OR IGNORE INTO settings(name, value) VALUES (?, ?)');
        } else {
            throw new RuntimeException('El motor de base de datos no es compatible con esta migración.');
        }

        $insertSetting->execute(['brand_name', 'la bodeguita']);

        $exchangeRate = $pdo->query("SELECT `value` FROM settings WHERE name = 'exchange_rate'")->fetchColumn();
        if ($exchangeRate === false) {
            try {
                $exchangeRate = fetchBcvRate()['rate'];
            } catch (ApiException) {
                return;
            }

            $insertSetting->execute(['exchange_rate', (string)$exchangeRate]);
        }
    }
};