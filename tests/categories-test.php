<?php
declare(strict_types=1);

putenv('BODEGA_DB_PATH=:memory:');
$_GET['action'] = 'status';
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();

register_shutdown_function(static function (): void {
    if (ob_get_level() > 0) {
        ob_end_clean();
    }

    try {
        $pdo = db();
        $categories = dashboardData($pdo)['categories'];
        if ($categories !== []) {
            throw new RuntimeException('Una base nueva no debe iniciar con categorías preinstaladas.');
        }
        $categoryColumns = array_column($pdo->query('PRAGMA table_info(categories)')->fetchAll(), 'name');
        if (in_array('is_active', $categoryColumns, true)) {
            throw new RuntimeException('Las categorías no deben tener un campo de estado.');
        }

        saveEntity($pdo, 'product', [
            'name' => 'Leche categorizada',
            'category_name' => 'Leche',
            'sale_price_usd' => '1',
            'fiado_price_usd' => '1',
        ]);
        $pdo->exec('ALTER TABLE categories ADD COLUMN is_active INTEGER NOT NULL DEFAULT 1 CHECK(is_active IN (0, 1))');
        $pdo->exec("UPDATE categories SET is_active = 0 WHERE name = 'Leche'");
        $pdo->exec("INSERT INTO categories(name, is_active) VALUES ('Quesos', 0)");
        ensureProductCategoryColumn($pdo);
        $categoryColumns = array_column($pdo->query('PRAGMA table_info(categories)')->fetchAll(), 'name');
        if (in_array('is_active', $categoryColumns, true)
            || (int)$pdo->query("SELECT COUNT(*) FROM categories WHERE name IN ('Leche', 'Quesos')")->fetchColumn() !== 2
            || $pdo->query("SELECT category_name FROM products WHERE name = 'Leche categorizada'")->fetchColumn() !== 'Leche') {
            throw new RuntimeException('La migración debe quitar el estado y conservar todas las categorías y sus productos.');
        }

        saveEntity($pdo, 'product', [
            'name' => 'Arroz categoría',
            'category_name' => 'Abarrotes',
            'sale_price_usd' => '1,20',
            'fiado_price_usd' => '1,10',
        ]);
        if ((int)$pdo->query("SELECT COUNT(*) FROM categories WHERE name = 'Abarrotes'")->fetchColumn() !== 1) {
            throw new RuntimeException('Guardar un producto con una categoría nueva debe registrarla.');
        }
        saveEntity($pdo, 'category', [
            'original_name' => 'Abarrotes',
            'name' => 'Alimentos',
        ]);
        if ($pdo->query("SELECT category_name FROM products WHERE name = 'Arroz categoría'")->fetchColumn() !== 'Alimentos') {
            throw new RuntimeException('Renombrar una categoría debe conservar la relación del producto.');
        }
        deleteEntity($pdo, 'category', 'Alimentos');
        if ($pdo->query("SELECT category_name FROM products WHERE name = 'Arroz categoría'")->fetchColumn() !== null) {
            throw new RuntimeException('Eliminar una categoría debe dejar sus productos sin categoría.');
        }

        fwrite(STDOUT, "categories-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';