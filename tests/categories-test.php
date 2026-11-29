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

        saveEntity($pdo, 'product', [
            'name' => 'Leche categorizada',
            'category_name' => 'Leche',
            'sale_price_usd' => '1',
            'fiado_price_usd' => '1',
        ]);
        $pdo->exec("UPDATE categories SET is_active = 0 WHERE name = 'Leche'");
        $pdo->exec("INSERT INTO categories(name, is_active) VALUES ('Quesos', 0)");
        ensureProductCategoryColumn($pdo);
        if ((int)$pdo->query("SELECT COUNT(*) FROM categories WHERE name = 'Leche'")->fetchColumn() !== 1
            || (int)$pdo->query("SELECT COUNT(*) FROM categories WHERE name = 'Quesos'")->fetchColumn() !== 0) {
            throw new RuntimeException('La migración debe quitar las categorías antiguas sin uso y conservar las asignadas a productos.');
        }

        saveEntity($pdo, 'product', [
            'name' => 'Arroz categoría',
            'category_name' => 'Abarrotes',
            'sale_price_usd' => '1,20',
            'fiado_price_usd' => '1,10',
        ]);
        if ($pdo->query("SELECT is_active FROM categories WHERE name = 'Abarrotes'")->fetchColumn() != 1) {
            throw new RuntimeException('Guardar un producto con una categoría nueva debe crearla activa.');
        }
        saveEntity($pdo, 'category', [
            'original_name' => 'Abarrotes',
            'name' => 'Alimentos',
            'is_active' => '1',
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