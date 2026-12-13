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
        $initialCategories = $pdo->query('SELECT name FROM categories ORDER BY name')->fetchAll();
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
            'id' => 'PRODUCTION-TEST-RECENT-COST-PURCHASE',
            'supplier_id' => 'J-12345678-9',
            'purchase_date' => '2026-11-28',
            'exchange_rate' => '50',
            'items' => [[
                'description' => 'Leche', 'sale_price_usd' => '3', 'fiado_price_usd' => '2,75',
                'quantity' => '10', 'subtotal' => '750', 'currency' => 'BS',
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
        $assertNear((float)$production['total_cost_usd'], 13, 'Costo estimado usando la compra más reciente de cada insumo');
        $assertNear((float)$production['unit_cost_usd'], 3.25, 'Costo estimado por unidad producida');
        $storedInputCosts = $pdo->prepare('SELECT product_name, unit_cost_usd FROM production_inputs WHERE production_id = ?');
        $storedInputCosts->execute([$productionId]);
        $storedInputCosts = array_column($storedInputCosts->fetchAll(PDO::FETCH_ASSOC), 'unit_cost_usd', 'product_name');
        $assertNear((float)($storedInputCosts['Leche'] ?? 0), 1.5, 'Costo unitario reciente de Leche guardado en el insumo');
        $assertNear((float)($storedInputCosts['Harina'] ?? 0), 2, 'Costo unitario reciente de Harina guardado en el insumo');
        $assertNear((float)$product['sale_price_usd'], 5.25, 'Precio de venta aplicado al producto producido');
        $assertNear((float)$product['fiado_price_usd'], 4.75, 'Precio de fiado aplicado al producto producido');
        $assertNear((float)$product['stock'], 4, 'Existencias de producto producido');
        $assertNear((float)$milk['highest_purchase_cost_usd'], 2, 'Mayor costo por unidad de Leche convertido desde Bs');
        $assertNear((float)$milk['stock'], 14, 'Stock de Leche tras consumo');
        $assertNear(availableProductStock($pdo, 'Harina'), 8, 'Stock de Harina tras consumo');

        savePurchase($pdo, [
            'id' => 'PRODUCTION-TEST-NEWER-COST-PURCHASE',
            'supplier_id' => 'J-12345678-9',
            'purchase_date' => '2026-11-29',
            'purchase_time' => '08:00',
            'exchange_rate' => '50',
            'items' => [[
                'description' => 'Leche', 'sale_price_usd' => '3', 'fiado_price_usd' => '2,75',
                'quantity' => '10', 'subtotal' => '1500', 'currency' => 'BS',
            ]],
        ]);
        $productionAfterNewPurchase = array_values(array_filter(
            dashboardData($pdo)['productions'],
            static fn(array $item): bool => (int)$item['id'] === $productionId
        ))[0] ?? null;
        $assertNear((float)($productionAfterNewPurchase['total_cost_usd'] ?? 0), 13, 'Una compra nueva no revaloriza producciones anteriores');

        savePurchase($pdo, [
            'id' => 'PRODUCTION-TEST-NEWER-COST-PURCHASE',
            'original_id' => 'PRODUCTION-TEST-NEWER-COST-PURCHASE',
            'supplier_id' => 'J-12345678-9',
            'purchase_date' => '2026-11-29',
            'purchase_time' => '08:00',
            'exchange_rate' => '50',
            'items' => [[
                'description' => 'Leche', 'sale_price_usd' => '3', 'fiado_price_usd' => '2,75',
                'quantity' => '10', 'subtotal' => '1000', 'currency' => 'BS',
            ]],
        ]);
        $correctedProduction = array_values(array_filter(
            dashboardData($pdo)['productions'],
            static fn(array $item): bool => (int)$item['id'] === $productionId
        ))[0] ?? null;
        $assertNear((float)($correctedProduction['total_cost_usd'] ?? 0), 16, 'Corregir la compra más reciente actualiza el costo de producciones anteriores');
        $correctedMilkCost = $pdo->prepare('SELECT unit_cost_usd FROM production_inputs WHERE production_id = ? AND product_name = ?');
        $correctedMilkCost->execute([$productionId, 'Leche']);
        $assertNear((float)$correctedMilkCost->fetchColumn(), 2, 'La corrección de compra actualiza el costo unitario histórico del insumo');

        $pdo->prepare('UPDATE purchase_items SET subtotal = 1500 WHERE purchase_id = ? AND product_name = ?')
            ->execute(['PRODUCTION-TEST-NEWER-COST-PURCHASE', 'Leche']);
        saveProduction($pdo, [
            'id' => $productionId,
            'production_description' => 'Queso',
            'production_date' => '2026-11-27',
            'quantity' => '4',
            'inputs' => [
                ['product_name' => 'Leche', 'quantity' => '6'],
                ['product_name' => 'Harina', 'quantity' => '2'],
            ],
            'sale_price_usd' => '5,25',
            'fiado_price_usd' => '4,75',
        ]);
        $editedProduction = array_values(array_filter(
            dashboardData($pdo)['productions'],
            static fn(array $item): bool => (int)$item['id'] === $productionId
        ))[0] ?? null;
        $assertNear((float)($editedProduction['total_cost_usd'] ?? 0), 16, 'Editar una producción no vuelve a cotizar sus insumos existentes');
        savePurchase($pdo, [
            'id' => 'PRODUCTION-TEST-NEWER-COST-PURCHASE',
            'original_id' => 'PRODUCTION-TEST-NEWER-COST-PURCHASE',
            'supplier_id' => 'J-12345678-9',
            'purchase_date' => '2026-11-29',
            'purchase_time' => '08:00',
            'exchange_rate' => '50',
            'items' => [[
                'description' => 'Leche', 'sale_price_usd' => '3', 'fiado_price_usd' => '2,75',
                'quantity' => '10', 'subtotal' => '1000', 'currency' => 'BS',
            ]],
        ]);

        $pdo->prepare('INSERT INTO products(code, name, official_name, sale_price_usd) VALUES (?, ?, ?, ?)')
            ->execute(['TEST-PROD-SIN-COMPRA', 'Insumo sin compras', 'Insumo sin compras', 7.5]);
        $pdo->prepare('INSERT INTO product_opening_stocks(product_name, quantity) VALUES (?, ?)')
            ->execute(['Insumo sin compras', 1]);
        $fallbackProductionId = saveProduction($pdo, [
            'production_description' => 'Queso',
            'production_date' => '2026-11-27',
            'quantity' => '1',
            'inputs' => [['product_name' => 'Insumo sin compras', 'quantity' => '1']],
            'sale_price_usd' => '5,25',
            'fiado_price_usd' => '4,75',
        ]);
        $fallbackCost = $pdo->prepare('SELECT unit_cost_usd FROM production_inputs WHERE production_id = ?');
        $fallbackCost->execute([$fallbackProductionId]);
        $assertNear((float)$fallbackCost->fetchColumn(), 7.5, 'Costo del insumo sin compras basado en su precio de venta');
        $assertNear(availableProductStock($pdo, 'Insumo sin compras'), 0, 'Consumo del insumo con existencia inicial');
        deleteEntity($pdo, 'production', $fallbackProductionId);
        $assertNear(availableProductStock($pdo, 'Insumo sin compras'), 1, 'Restauración de existencia inicial al eliminar la producción');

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
        $assertNear(availableProductStock($pdo, 'Leche'), 18, 'La segunda producción consume los insumos de la receta guardada');
        $assertNear(availableProductStock($pdo, 'Harina'), 6, 'El segundo lote consume harina según su receta');

        saveEntity($pdo, 'recipe', [
            'product_name' => 'Queso',
            'inputs' => [['product_name' => 'Leche', 'quantity' => '3']],
        ]);
        $updatedRecipeInputs = $pdo->query("SELECT input_product_name, quantity FROM recipe_inputs WHERE recipe_product_name = 'Queso'")->fetchAll();
        if (count($updatedRecipeInputs) !== 1 || $updatedRecipeInputs[0]['input_product_name'] !== 'Leche') {
            throw new RuntimeException('Editar una receta debe reemplazar sus insumos.');
        }
        $assertNear((float)$updatedRecipeInputs[0]['quantity'], 3, 'Cantidad editada en la receta');
        deleteEntity($pdo, 'recipe', 'Queso');
        if ((int)$pdo->query("SELECT COUNT(*) FROM recipes WHERE product_name = 'Queso'")->fetchColumn() !== 0) {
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
        $assertNear(availableProductStock($pdo, 'Leche'), 24, 'El rechazo por insuficiencia no debe alterar el stock');

        $fiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente de producción',
            'fiado_date' => '2026-11-29',
            'items' => [['product_id' => 'Queso', 'quantity' => '4', 'unit_price_usd' => '4,75']],
        ]);
        if ((int)$pdo->query("SELECT COUNT(*) FROM clients WHERE nickname = 'Cliente de producción'")->fetchColumn() !== 1) {
            throw new RuntimeException('Guardar un fiado con un cliente nuevo debe registrar también al cliente.');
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
        $assertNear(availableProductStock($pdo, 'Leche'), 30, 'Eliminar lote restaura los insumos');
        $assertNear(availableProductStock($pdo, 'Harina'), 10, 'Eliminar todos los lotes restaura los insumos');

        $legacy = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $legacy->exec('PRAGMA foreign_keys = ON');
        $legacy->exec("CREATE TABLE products (name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL, fiado_price_usd REAL NOT NULL DEFAULT 0, sale_price_usd REAL NOT NULL DEFAULT 0, category TEXT NOT NULL DEFAULT '')");
        $legacy->exec("CREATE TABLE productions (id INTEGER PRIMARY KEY AUTOINCREMENT, product_name TEXT NOT NULL, date TEXT NOT NULL, quantity REAL NOT NULL, cost REAL NOT NULL, currency TEXT NOT NULL, exchange_rate REAL NOT NULL DEFAULT 0, milk_quantity REAL NOT NULL DEFAULT 0)");
        $legacy->exec("INSERT INTO products(name) VALUES ('Queso'), ('Leche')");
        $legacy->exec("INSERT INTO productions(product_name, date, quantity, cost, currency, exchange_rate, milk_quantity) VALUES ('Queso', '2026-11-27', 2, 4, 'USD', 0, 3)");
        $legacy->exec("CREATE TABLE production_recipes (product_name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE CASCADE)");
        $legacy->exec("CREATE TABLE production_recipe_inputs (production_product_name TEXT NOT NULL REFERENCES production_recipes(product_name) ON UPDATE CASCADE ON DELETE CASCADE, input_product_name TEXT NOT NULL REFERENCES products(name) ON UPDATE CASCADE ON DELETE RESTRICT, quantity REAL NOT NULL CHECK(quantity > 0), PRIMARY KEY (production_product_name, input_product_name))");
        $legacy->exec('CREATE INDEX idx_production_recipe_inputs_product ON production_recipe_inputs(input_product_name)');
        $legacy->exec("INSERT INTO production_recipes(product_name) VALUES ('Queso')");
        $legacy->exec("INSERT INTO production_recipe_inputs(production_product_name, input_product_name, quantity) VALUES ('Queso', 'Leche', 2)");
        initializeSqliteSchema($legacy);
        migrateProductionRecipeTables($legacy);
        $legacyProduction = $legacy->query('SELECT quantity FROM productions')->fetch();
        $legacyInputs = $legacy->query("SELECT product_name, quantity, unit_cost_usd FROM production_inputs WHERE production_id = 1")->fetch();
        $legacyProductionColumns = testTableColumns($legacy, 'productions');
        $legacyRecipeColumns = testTableColumns($legacy, 'recipe_inputs');
        $legacyRecipeInput = $legacy->query("SELECT input_product_name, quantity FROM recipe_inputs WHERE recipe_product_name = 'Queso'")->fetch();
        $legacyRecipeForeignKeys = $legacy->query('PRAGMA foreign_key_list(recipe_inputs)')->fetchAll();
        $hasRecipeForeignKey = false;
        foreach ($legacyRecipeForeignKeys as $foreignKey) {
            if ($foreignKey['table'] === 'recipes' && $foreignKey['from'] === 'recipe_product_name' && $foreignKey['to'] === 'product_name') {
                $hasRecipeForeignKey = true;
                break;
            }
        }
        $recipeTableNames = array_map('strval', $legacy->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name IN ('production_recipes', 'production_recipe_inputs', 'recipes', 'recipe_inputs')")->fetchAll(PDO::FETCH_COLUMN));
        sort($recipeTableNames, SORT_STRING);
        $recipeIndexes = array_map('strval', $legacy->query('PRAGMA index_list(recipe_inputs)')->fetchAll(PDO::FETCH_COLUMN, 1));
        if (!$legacyProduction || (float)$legacyProduction['quantity'] !== 2.0
            || !$legacyInputs || $legacyInputs['product_name'] !== 'Leche' || (float)$legacyInputs['quantity'] !== 3.0
            || abs((float)$legacyInputs['unit_cost_usd'] - (4 / 3)) > 0.0001
            || !$legacyRecipeInput || $legacyRecipeInput['input_product_name'] !== 'Leche' || (float)$legacyRecipeInput['quantity'] !== 2.0
            || !isset($legacyRecipeColumns['recipe_product_name']) || isset($legacyRecipeColumns['production_product_name'])
            || !$hasRecipeForeignKey
            || $recipeTableNames !== ['recipe_inputs', 'recipes']
            || !in_array('idx_recipe_inputs_product', $recipeIndexes, true)
            || in_array('idx_production_recipe_inputs_product', $recipeIndexes, true)
            || $legacy->query('PRAGMA foreign_key_check')->fetch()
            || isset($legacyProductionColumns['cost']) || isset($legacyProductionColumns['currency']) || isset($legacyProductionColumns['exchange_rate'])
            || isset(testTableColumns($legacy, 'productions')['milk_quantity'])
            || isset(testTableColumns($legacy, 'products')['category'])) {
            throw new RuntimeException('La migración debe conservar los lotes, sus costos históricos y las recetas con sus relaciones.');
        }

        $ambiguousLegacy = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $ambiguousLegacy->exec("CREATE TABLE productions (id INTEGER PRIMARY KEY, cost REAL NOT NULL, currency TEXT NOT NULL, exchange_rate REAL NOT NULL DEFAULT 0)");
        $ambiguousLegacy->exec("CREATE TABLE production_inputs (production_id INTEGER NOT NULL, product_name TEXT NOT NULL, quantity REAL NOT NULL, PRIMARY KEY (production_id, product_name))");
        $ambiguousLegacy->exec("INSERT INTO productions(id, cost, currency, exchange_rate) VALUES (1, 12, 'USD', 0)");
        $ambiguousLegacy->exec("INSERT INTO production_inputs(production_id, product_name, quantity) VALUES (1, 'Leche', 2), (1, 'Harina', 3)");
        try {
            migrateProductionInputCosts($ambiguousLegacy);
            throw new RuntimeException('La migración no debe descartar un costo histórico que no puede distribuirse entre varios insumos.');
        } catch (RuntimeException $error) {
            if (!str_contains($error->getMessage(), 'varios insumos')) {
                throw $error;
            }
        }
        if (!isset(testTableColumns($ambiguousLegacy, 'productions')['cost'])
            || (float)$ambiguousLegacy->query('SELECT cost FROM productions WHERE id = 1')->fetchColumn() !== 12.0) {
            throw new RuntimeException('Una migración ambigua debe conservar el costo histórico original.');
        }

        fwrite(STDOUT, "production-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';