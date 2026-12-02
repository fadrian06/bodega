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
        if (dashboardData($pdo)['brands'] !== []) {
            throw new RuntimeException('Una base nueva no debe iniciar con marcas preinstaladas.');
        }

        $pdo->exec("INSERT INTO products(code, name, official_name, brand) VALUES ('LEGACY-BRAND-1', 'Producto heredado', 'Producto heredado', 'Marca heredada')");
        ensureBrandSchema($pdo);
        if ($pdo->query("SELECT name FROM brands WHERE name = 'Marca heredada'")->fetchColumn() !== 'Marca heredada') {
            throw new RuntimeException('La migración debe registrar las marcas que ya tienen los productos.');
        }

        saveEntity($pdo, 'product', [
            'name' => 'Producto con marca nueva',
            'brand' => 'Marca creada con producto',
            'presentation' => '500 g',
            'sale_price_usd' => '2',
            'fiado_price_usd' => '2',
        ]);
        if ($pdo->query("SELECT brand FROM products WHERE name = 'Producto con marca nueva'")->fetchColumn() !== 'Marca creada con producto'
            || $pdo->query("SELECT name FROM brands WHERE name = 'Marca creada con producto'")->fetchColumn() !== 'Marca creada con producto') {
            throw new RuntimeException('Al escribir una marca nueva en el producto, debe registrarse también en Marcas.');
        }

        saveEntity($pdo, 'product_brand', [
            'original_name' => 'Marca creada con producto',
            'name' => 'Marca renombrada',
        ]);
        if ($pdo->query("SELECT brand FROM products WHERE name = 'Producto con marca nueva'")->fetchColumn() !== 'Marca renombrada') {
            throw new RuntimeException('Renombrar una marca debe actualizar los productos asociados.');
        }

        try {
            deleteEntity($pdo, 'product_brand', 'Marca renombrada');
            throw new RuntimeException('No se puede eliminar una marca asignada a un producto.');
        } catch (ApiException $error) {
            if ($error->status !== 409) {
                throw $error;
            }
        }

        saveEntity($pdo, 'product_brand', ['name' => 'Marca sin productos']);
        deleteEntity($pdo, 'product_brand', 'Marca sin productos');
        if ((int)$pdo->query("SELECT COUNT(*) FROM brands WHERE name = 'Marca sin productos'")->fetchColumn() !== 0) {
            throw new RuntimeException('Se debe poder eliminar una marca sin productos asociados.');
        }
        if (permissionForEntity('product_brand') !== 'brands') {
            throw new RuntimeException('La gestión de marcas debe tener un permiso independiente.');
        }

        fwrite(STDOUT, "brands-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';