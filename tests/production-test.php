<?php
declare(strict_types=1);

require __DIR__ . '/schema-test-helpers.php';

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
        $assertNear = static function (float $actual, float $expected, string $field): void {
            if (abs($actual - $expected) > 0.0001) {
                throw new RuntimeException("{$field}: esperado {$expected}, recibido {$actual}.");
            }
        };
        $initialProducts = $pdo->query('SELECT name FROM products')->fetchAll(PDO::FETCH_COLUMN);
        if ($initialProducts !== []) {
            throw new RuntimeException('Una base nueva no debe iniciar con productos preinstalados.');
        }
        $initialCategories = $pdo->query('SELECT name, is_active FROM categories ORDER BY name')->fetchAll();
        if ($initialCategories !== []) {
            throw new RuntimeException('Una base nueva no debe iniciar con categorías preinstaladas.');
        }

        $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)')->execute(['Proveedor de prueba', 'J-12345678-9']);
        savePurchase($pdo, [
            'id' => 'PRODUCTION-TEST-PURCHASE',
            'supplier_id' => 'J-12345678-9',
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => 'Leche', 'product_code' => 'TEST-PROD-LECHE', 'sale_price_usd' => '3', 'fiado_price_usd' => '2,75',
                'quantity' => '10', 'subtotal' => '20', 'currency' => 'USD',
            ], [
                'description' => 'Harina', 'product_code' => 'TEST-PROD-HARINA', 'sale_price_usd' => '2,50', 'fiado_price_usd' => '2,25',
                'quantity' => '10', 'subtotal' => '20', 'currency' => 'USD',
            ]],
        ]);
        savePurchase($pdo, [
            'id' => 'PRODUCTION-TEST-HIGH-COST-PURCHASE',
            'supplier_id' => 'J-12345678-9',
            'purchase_date' => '2026-11-28',
            'exchange_rate' => '50',
            'items' => [[
                'description' => 'Leche', 'sale_price_usd' => '3', 'fiado_price_usd' => '2,75',
                'quantity' => '10', 'subtotal' => '1500', 'currency' => 'BS',
            ]],
        ]);

        $productionId = saveProduction($pdo, [
            'production_description' => 'Queso',
            'product_code' => 'TEST-PROD-QUESO',
            'production_date' => '2026-11-27',
            'quantity' => '4',
            'inputs' => [
                ['product_name' => 'Leche', 'quantity' => '6'],
                ['product_name' => 'Harina', 'quantity' => '2'],
            ],
            'sale_price_usd' => '5,25',
            'fiado_price_usd' => '4,75',
            'save_recipe' => '1',
        ]);
        $data = dashboardData($pdo);
        $production = array_values(array_filter($data['productions'], static fn(array $item): bool => (int)$item['id'] === $productionId))[0] ?? null;
        $product = array_values(array_filter($data['products'], static fn(array $item): bool => $item['name'] === 'Queso'))[0] ?? null;
        $milk = array_values(array_filter($data['products'], static fn(array $item): bool => $item['name'] === 'Leche'))[0] ?? null;
        if (!$production || !$product || count($production['inputs']) !== 2 || count($data['productionRecipes']) !== 1) {
            throw new RuntimeException('La producción debe guardar el producto, sus insumos y su configuración reutilizable.');
        }
        $assertNear((float)$production['total_cost_usd'], 22, 'Costo estimado con el mayor costo de compra de cada insumo');
        $assertNear((float)$production['unit_cost_usd'], 5.5, 'Costo estimado por unidad producida');
        $assertNear((float)$product['sale_price_usd'], 5.25, 'Precio de venta aplicado al producto producido');
        $assertNear((float)$product['fiado_price_usd'], 4.75, 'Precio de fiado aplicado al producto producido');
        $assertNear((float)$product['stock'], 4, 'Existencias de producto producido');
        $assertNear((float)$milk['highest_purchase_cost_usd'], 3, 'Mayor costo por unidad de Leche convertido desde Bs');
        $assertNear((float)$milk['stock'], 14, 'Stock de Leche tras consumo');
        $assertNear(availableProductStock($pdo, 'Harina'), 8, 'Stock de Harina tras consumo');

        $recipe = $data['productionRecipes'][0];
        $assertNear((float)$recipe['inputs'][0]['quantity'], 2, 'Cantidad guardada en la receta');
        $secondProductionId = saveProduction($pdo, [
            'production_description' => $recipe['product_name'],
            'production_date' => '2026-11-28',
            'quantity' => '1',
            'inputs' => $recipe['inputs'],
            'sale_price_usd' => '5,25',
            'fiado_price_usd' => '4,75',
        ]);
        $assertNear(availableProductStock($pdo, 'Leche'), 8, 'La segunda producción consume los insumos de la receta guardada');
        $assertNear(availableProductStock($pdo, 'Harina'), 6, 'El segundo lote consume harina según su receta');

        saveEntity($pdo, 'recipe', [
            'product_name' => 'Queso',
            'inputs' => [['product_name' => 'Leche', 'quantity' => '3']],
        ]);
        $updatedRecipeInputs = $pdo->query("SELECT input_product_name, quantity FROM production_recipe_inputs WHERE production_product_name = 'Queso'")->fetchAll();
        if (count($updatedRecipeInputs) !== 1 || $updatedRecipeInputs[0]['input_product_name'] !== 'Leche') {
            throw new RuntimeException('Editar una receta debe reemplazar sus insumos.');
        }
        $assertNear((float)$updatedRecipeInputs[0]['quantity'], 3, 'Cantidad editada en la receta');
        deleteEntity($pdo, 'recipe', 'Queso');
        if ((int)$pdo->query("SELECT COUNT(*) FROM production_recipes WHERE product_name = 'Queso'")->fetchColumn() !== 0) {
            throw new RuntimeException('Eliminar una receta no debe dejarla disponible en Producciones.');
        }

        saveProduction($pdo, [
            'id' => $secondProductionId,
            'production_description' => 'Pan',
            'product_code' => 'TEST-PROD-PAN',
            'production_date' => '2026-11-29',
            'quantity' => '3',
            'inputs' => [['product_name' => 'Harina', 'quantity' => '1,5']],
            'sale_price_usd' => '0,99',
            'fiado_price_usd' => '0,88',
        ]);
        $assertNear(availableProductStock($pdo, 'Pan'), 3, 'Crear un producto nuevo al registrar una producción');
        $assertNear(availableProductStock($pdo, 'Queso'), 4, 'Cambiar producto producido al editar un lote');
        $assertNear(availableProductStock($pdo, 'Harina'), 6.5, 'Restaurar/recalcular los insumos al editar un lote');
        $assertNear((float)$pdo->query("SELECT sale_price_usd FROM products WHERE name = 'Pan'")->fetchColumn(), 0.99, 'Precio de venta de producto producido');

        try {
            saveProduction($pdo, [
                'production_description' => 'Pan',
                'production_date' => '2026-11-29',
                'quantity' => '1',
                'inputs' => [['product_name' => 'Leche', 'quantity' => '100']],
                'sale_price_usd' => '1',
                'fiado_price_usd' => '1',
            ]);
            throw new RuntimeException('No debe consumirse más inventario del disponible.');
        } catch (ApiException) {
        }
        $assertNear(availableProductStock($pdo, 'Leche'), 14, 'El rechazo por insuficiencia no debe alterar el stock');

        $fiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente de producción',
            'fiado_date' => '2026-11-29',
            'items' => [['product_id' => 'Queso', 'quantity' => '4', 'unit_price_usd' => '4,75']],
        ]);
        if ((int)$pdo->query("SELECT COUNT(*) FROM clients WHERE nickname = 'Cliente de producción'")->fetchColumn() !== 1) {
            throw new RuntimeException('Guardar un fiao con un cliente nuevo debe registrar también al cliente.');
        }
        foreach ([
            static fn() => saveProduction($pdo, [
                'id' => $productionId, 'production_description' => 'Queso', 'production_date' => '2026-11-27',
                'quantity' => '2', 'inputs' => [['product_name' => 'Leche', 'quantity' => '1']],
                'sale_price_usd' => '5,25', 'fiado_price_usd' => '4,75',
            ]),
            static fn() => deleteEntity($pdo, 'production', $productionId),
        ] as $unsafeChange) {
            try {
                $unsafeChange();
                throw new RuntimeException('No debe reducirse el producto producido por debajo de lo fiado.');
            } catch (ApiException $error) {
                if (!str_contains($error->getMessage(), 'Queso')) {
                    throw $error;
                }
            }
        }
        $assertNear(availableProductStock($pdo, 'Queso'), 0, 'El inventario queda intacto tras rechazar reducciones inseguras');
        deleteEntity($pdo, 'fiado', $fiadoId);
        deleteEntity($pdo, 'production', $productionId);
        deleteEntity($pdo, 'production', $secondProductionId);
        $assertNear(availableProductStock($pdo, 'Queso'), 0, 'Eliminar lotes restaura el stock producido');
        $assertNear(availableProductStock($pdo, 'Leche'), 20, 'Eliminar lote restaura los insumos');
        $assertNear(availableProductStock($pdo, 'Harina'), 10, 'Eliminar todos los lotes restaura los insumos');

        $legacy = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $legacy->exec('PRAGMA foreign_keys = ON');
        $legacy->exec("CREATE TABLE products (name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL, fiado_price_usd REAL NOT NULL DEFAULT 0, sale_price_usd REAL NOT NULL DEFAULT 0, category TEXT NOT NULL DEFAULT '')");
        $legacy->exec("CREATE TABLE productions (id INTEGER PRIMARY KEY AUTOINCREMENT, product_name TEXT NOT NULL, date TEXT NOT NULL, quantity REAL NOT NULL, cost REAL NOT NULL, currency TEXT NOT NULL, exchange_rate REAL NOT NULL DEFAULT 0, milk_quantity REAL NOT NULL DEFAULT 0)");
        $legacy->exec("INSERT INTO products(name) VALUES ('Queso')");
        $legacy->exec("INSERT INTO productions(product_name, date, quantity, cost, currency, exchange_rate, milk_quantity) VALUES ('Queso', '2026-11-27', 2, 4, 'USD', 0, 3)");
        initializeSqliteSchema($legacy);
        $legacyProduction = $legacy->query('SELECT quantity, cost FROM productions')->fetch();
        $legacyInputs = $legacy->query("SELECT product_name, quantity FROM production_inputs WHERE production_id = 1")->fetch();
        if (!$legacyProduction || (float)$legacyProduction['quantity'] !== 2.0 || (float)$legacyProduction['cost'] !== 4.0
            || !$legacyInputs || $legacyInputs['product_name'] !== 'Leche' || (float)$legacyInputs['quantity'] !== 3.0
            || isset(testTableColumns($legacy, 'productions')['milk_quantity'])
            || isset(testTableColumns($legacy, 'products')['category'])) {
            throw new RuntimeException('La migración debe conservar los lotes y convertir el consumo de leche en insumos genéricos.');
        }

        fwrite(STDOUT, "production-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';