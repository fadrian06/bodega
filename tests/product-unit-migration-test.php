<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/app/functions.php';

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec('CREATE TABLE categories (name TEXT PRIMARY KEY)');
$pdo->exec('CREATE TABLE brands (name TEXT PRIMARY KEY)');
$pdo->exec(<<<'SQL'
    CREATE TABLE products (
        code TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
        name TEXT UNIQUE COLLATE NOCASE NOT NULL,
        fiado_price_usd REAL NOT NULL DEFAULT 0,
        sale_price_usd REAL NOT NULL DEFAULT 0,
        initial_stock REAL NOT NULL DEFAULT 0 CHECK(initial_stock >= 0),
        category_name TEXT REFERENCES categories(name) ON UPDATE CASCADE ON DELETE SET NULL,
        brand_name TEXT REFERENCES brands(name) ON UPDATE CASCADE ON DELETE SET NULL,
        presentation TEXT NOT NULL DEFAULT '',
        aliases TEXT NOT NULL DEFAULT '[]',
        unit TEXT NOT NULL DEFAULT 'unit' CHECK(unit IN ('unit', 'kg', 'l')),
        allow_decimals INTEGER NOT NULL DEFAULT 1 CHECK(allow_decimals IN (0, 1))
    )
    SQL);
$pdo->exec('CREATE TABLE product_history (product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT)');
$pdo->exec("INSERT INTO categories(name) VALUES ('Abarrotes')");
$pdo->exec("INSERT INTO brands(name) VALUES ('Marca')");
$pdo->exec("INSERT INTO products(code, name, initial_stock, category_name, brand_name, unit, allow_decimals) VALUES ('UNIT-1', 'Unidad', 2.5, 'Abarrotes', 'Marca', 'unit', 1)");
$pdo->exec("INSERT INTO products(code, name, initial_stock, unit, allow_decimals) VALUES ('KG-1', 'Kilo', 1.25, 'kg', 0)");
$pdo->exec("INSERT INTO product_history(product_name) VALUES ('Unidad')");

ensureProductUnitSchema($pdo);
ensureProductUnitSchema($pdo);

$columns = [];
foreach ($pdo->query('PRAGMA table_info(products)')->fetchAll(PDO::FETCH_ASSOC) as $column) {
    $columns[(string)$column['name']] = $column;
}
$products = $pdo->query('SELECT name, initial_stock, category_name, brand_name, unit FROM products ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
$history = $pdo->query('SELECT product_name FROM product_history')->fetchColumn();
if (isset($columns['allow_decimals']) || (int)($columns['unit']['notnull'] ?? 1) !== 0
    || ($columns['unit']['dflt_value'] ?? null) !== null
    || $products[1]['unit'] !== null || (float)$products[1]['initial_stock'] !== 2.5
    || $products[0]['unit'] !== 'kg' || (float)$products[0]['initial_stock'] !== 1.25
    || $products[1]['category_name'] !== 'Abarrotes' || $products[1]['brand_name'] !== 'Marca'
    || $history !== 'Unidad' || $pdo->query('PRAGMA foreign_key_check')->fetchAll() !== []) {
    throw new RuntimeException('La migración debe quitar allow_decimals, convertir unit a NULL y conservar los productos y sus referencias.');
}

$legacyNullablePdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$legacyNullablePdo->exec('CREATE TABLE categories (name TEXT PRIMARY KEY)');
$legacyNullablePdo->exec('CREATE TABLE brands (name TEXT PRIMARY KEY)');
$legacyNullablePdo->exec(<<<'SQL'
    CREATE TABLE products (
        code TEXT PRIMARY KEY COLLATE NOCASE NOT NULL,
        name TEXT UNIQUE COLLATE NOCASE NOT NULL,
        fiado_price_usd REAL NOT NULL DEFAULT 0,
        sale_price_usd REAL NOT NULL DEFAULT 0,
        initial_stock REAL NOT NULL DEFAULT 0 CHECK(initial_stock >= 0),
        category_name TEXT REFERENCES categories(name) ON UPDATE CASCADE ON DELETE SET NULL,
        brand_name TEXT REFERENCES brands(name) ON UPDATE CASCADE ON DELETE SET NULL,
        presentation TEXT NOT NULL DEFAULT '',
        aliases TEXT NOT NULL DEFAULT '[]',
        unit TEXT NULL CHECK(unit IS NULL OR unit IN ('unit', 'kg', 'l'))
    )
    SQL);
$legacyNullablePdo->exec("INSERT INTO products(code, name, unit) VALUES ('UNIT-2', 'Unidad nullable', 'unit')");
ensureProductUnitSchema($legacyNullablePdo);
if ($legacyNullablePdo->query("SELECT unit FROM products WHERE name = 'Unidad nullable'")->fetchColumn() !== null) {
    throw new RuntimeException('La migración debe eliminar también el valor unit cuando la columna antigua ya era nullable.');
}
try {
    $legacyNullablePdo->exec("UPDATE products SET unit = 'unit' WHERE name = 'Unidad nullable'");
    throw new RuntimeException('El nuevo esquema no debe volver a aceptar unit como valor de la columna.');
} catch (PDOException) {
}

fwrite(STDOUT, "product-unit-migration-test-passed\n");