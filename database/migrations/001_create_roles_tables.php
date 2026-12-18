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
                CREATE TABLE IF NOT EXISTS roles (
                    name VARCHAR(80) NOT NULL,
                    is_system TINYINT(1) NOT NULL DEFAULT 0,
                    PRIMARY KEY (name)
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS role_permissions (
                    role_name VARCHAR(80) NOT NULL,
                    permission VARCHAR(40) NOT NULL,
                    PRIMARY KEY (role_name, permission),
                    CONSTRAINT fk_role_permissions_role FOREIGN KEY (role_name) REFERENCES roles(name) ON UPDATE CASCADE ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARACTER SET=utf8mb4 COLLATE=utf8mb4_unicode_ci
                SQL);
            $insertRole = $pdo->prepare('INSERT IGNORE INTO roles(name, is_system) VALUES (?, ?)');
            $insertPermission = $pdo->prepare('INSERT IGNORE INTO role_permissions(role_name, permission) VALUES (?, ?)');
        } elseif ($driver === 'sqlite') {
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS roles (
                    name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
                    is_system INTEGER NOT NULL DEFAULT 0 CHECK(is_system IN (0, 1))
                )
                SQL);
            $pdo->exec(<<<'SQL'
                CREATE TABLE IF NOT EXISTS role_permissions (
                    role_name TEXT NOT NULL REFERENCES roles(name) ON UPDATE CASCADE ON DELETE CASCADE,
                    permission TEXT NOT NULL,
                    PRIMARY KEY (role_name, permission)
                )
                SQL);
            $insertRole = $pdo->prepare('INSERT OR IGNORE INTO roles(name, is_system) VALUES (?, ?)');
            $insertPermission = $pdo->prepare('INSERT OR IGNORE INTO role_permissions(role_name, permission) VALUES (?, ?)');
        } else {
            throw new RuntimeException('El motor de base de datos no es compatible con esta migración.');
        }

        $insertRole->execute(['Administrador', 1]);

        foreach (array_keys(rolePermissionCatalog()) as $permission) {
            $insertPermission->execute(['Administrador', $permission]);
        }
    }
};