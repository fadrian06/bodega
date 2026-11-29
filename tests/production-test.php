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
        $products = $pdo->query('SELECT name FROM products ORDER BY name')->fetchAll(PDO::FETCH_COLUMN);
        foreach (['Leche', 'Queso'] as $requiredProduct) {
            if (!in_array($requiredProduct, $products, true)) {
                throw new RuntimeException("Debe existir el producto preinstalado {$requiredProduct}.");
            }
        }
        $pdo->exec("DELETE FROM products WHERE name IN ('Leche', 'Queso')");
        ensureProductionMilkQuantityColumn($pdo);
        $seededAgain = $pdo->query("SELECT name FROM products WHERE name IN ('Leche', 'Queso') ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        if ($seededAgain !== ['Leche', 'Queso']) {
            throw new RuntimeException('Los productos permanentes deben reponerse si faltan.');
        }

        $pdo->prepare('INSERT INTO suppliers(name, rif) VALUES (?, ?)')->execute(['Proveedor de prueba', 'J-12345678-9']);
        $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)')->execute(['Cliente de prueba']);
        savePurchase($pdo, [
            'id' => 'PRODUCTION-TEST-PURCHASE',
            'supplier_id' => 'J-12345678-9',
            'purchase_date' => '2026-11-27',
            'exchange_rate' => '',
            'items' => [[
                'description' => 'Leche',
                'sale_price_usd' => '3',
                'fiado_price_usd' => '2,75',
                'quantity' => '10',
                'subtotal' => '20',
                'currency' => 'USD',
            ], [
                'description' => 'Queso',
                'sale_price_usd' => '4',
                'fiado_price_usd' => '3,50',
                'quantity' => '5',
                'subtotal' => '10',
                'currency' => 'USD',
            ]],
        ]);
        savePurchase($pdo, [
            'id' => 'PRODUCTION-TEST-HIGH-COST-PURCHASE',
            'supplier_id' => 'J-12345678-9',
            'purchase_date' => '2026-11-28',
            'exchange_rate' => '50',
            'items' => [[
                'description' => 'Leche',
                'sale_price_usd' => '3',
                'fiado_price_usd' => '2,75',
                'quantity' => '10',
                'subtotal' => '1500',
                'currency' => 'BS',
            ]],
        ]);

        $productionId = saveProduction($pdo, [
            'product_name' => 'Queso',
            'production_date' => '2026-11-27',
            'quantity' => '4',
            'milk_quantity' => '6',
            'sale_price_usd' => '5,25',
            'fiado_price_usd' => '4,75',
        ]);
        $data = dashboardData($pdo);
        $production = array_values(array_filter($data['productions'], static fn(array $item): bool => (int)$item['id'] === $productionId))[0] ?? null;
        $product = array_values(array_filter($data['products'], static fn(array $item): bool => $item['id'] === 'Queso'))[0] ?? null;
        $milk = array_values(array_filter($data['products'], static fn(array $item): bool => $item['id'] === 'Leche'))[0] ?? null;
        if (!$production || !$product) {
            throw new RuntimeException('No se encontró la producción o el producto registrado.');
        }

        $assertNear = static function (float $actual, float $expected, string $field): void {
            if (abs($actual - $expected) > 0.0001) {
                throw new RuntimeException("{$field}: esperado {$expected}, recibido {$actual}.");
            }
        };
        $assertNear((float)$production['milk_quantity'], 6, 'Leche consumida en el lote');
        $assertNear((float)$production['total_cost_usd'], 18, 'Costo estimado usando la compra de leche más cara convertida a USD');
        $assertNear((float)$production['unit_cost_usd'], 4.5, 'Costo estimado por kilo de queso con el mayor costo de leche');
        $assertNear((float)$product['sale_price_usd'], 5.25, 'Precio de venta del queso actualizado desde Producciones');
        $assertNear((float)$product['fiado_price_usd'], 4.75, 'Precio de fiado del queso actualizado desde Producciones');
        $assertNear((float)$product['stock'], 9, 'Existencias de queso con producción');
        $assertNear((float)$product['highest_purchase_cost_usd'], 2, 'Costo unitario más alto de compra del queso');
        $assertNear((float)$milk['highest_purchase_cost_usd'], 3, 'Costo unitario más alto de compra de leche convertido a USD');
        $assertNear((float)$milk['stock'], 14, 'Existencias de leche luego de consumir seis litros');
        if ($product['stock_unit'] !== 'kilos' || $milk['stock_unit'] !== 'litros') {
            throw new RuntimeException('Leche debe mostrarse por litros y Queso por kilos.');
        }
        saveProduction($pdo, [
            'id' => $productionId,
            'product_name' => 'Queso',
            'production_date' => '2026-11-27',
            'quantity' => '4',
            'milk_quantity' => '6',
            'sale_price_usd' => '6,50',
            'fiado_price_usd' => '5,50',
        ]);
        $assertNear((float)$pdo->query("SELECT sale_price_usd FROM products WHERE name = 'Queso'")->fetchColumn(), 6.5, 'Precio de venta del queso actualizado al editar una producción');
        $assertNear((float)$pdo->query("SELECT fiado_price_usd FROM products WHERE name = 'Queso'")->fetchColumn(), 5.5, 'Precio de fiado del queso actualizado al editar una producción');

        foreach ([
            static fn() => saveProduction($pdo, [
                'product_name' => 'Harina',
                'production_date' => '2026-11-27',
                'quantity' => '1',
                'milk_quantity' => '1',
            ]),
            static fn() => saveProduction($pdo, [
                'product_name' => 'Queso',
                'production_date' => '2026-11-27',
                'quantity' => '1',
                'milk_quantity' => '21',
            ]),
        ] as $invalidProduction) {
            try {
                $invalidProduction();
                throw new RuntimeException('Debe rechazarse producir otro producto o consumir más leche que la disponible.');
            } catch (ApiException) {
            }
        }

        $fiadoId = saveFiado($pdo, [
            'client_id' => 'Cliente de prueba',
            'fiado_date' => '2026-11-27',
            'items' => [[
                'product_id' => 'Queso',
                'quantity' => '8',
                'unit_price_usd' => '3',
            ]],
        ]);
        $assertNear(availableProductStock($pdo, 'Queso'), 1, 'Stock de queso luego de registrar fiados');
        $assertNear(availableProductStock($pdo, 'Leche'), 14, 'Stock de leche luego del fiao de queso');

        foreach ([
            static fn() => saveProduction($pdo, [
                'id' => $productionId,
                'product_name' => 'Queso',
                'production_date' => '2026-11-27',
                'quantity' => '2',
                'milk_quantity' => '5',
            ]),
            static fn() => deleteEntity($pdo, 'production', $productionId),
        ] as $unsafeChange) {
            try {
                $unsafeChange();
                throw new RuntimeException('Se permitió reducir la producción por debajo de las unidades fiadas.');
            } catch (ApiException $error) {
                if (!str_contains($error->getMessage(), 'fiad')) {
                    throw $error;
                }
            }
        }
        $assertNear(availableProductStock($pdo, 'Queso'), 1, 'Stock conservado al rechazar cambios inseguros');
        $assertNear(availableProductStock($pdo, 'Leche'), 14, 'Consumo de leche conservado al rechazar cambios inseguros');

        deleteEntity($pdo, 'fiado', $fiadoId);
        deleteEntity($pdo, 'production', $productionId);
        $assertNear(availableProductStock($pdo, 'Queso'), 5, 'Stock de queso luego de eliminar producción');
        $assertNear(availableProductStock($pdo, 'Leche'), 20, 'La leche vuelve al inventario al eliminar producción');

        try {
            saveProduction($pdo, [
                'product_name' => 'Queso',
                'production_date' => '2026-11-27',
                'quantity' => '1',
                'milk_quantity' => '0',
            ]);
            throw new RuntimeException('No debe aceptarse una producción sin indicar leche consumida.');
        } catch (ApiException) {
        }

        $legacy = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $legacy->exec("CREATE TABLE products (name TEXT PRIMARY KEY COLLATE NOCASE NOT NULL, price_usd REAL NOT NULL DEFAULT 0)");
        $legacy->exec("CREATE TABLE productions (id INTEGER PRIMARY KEY AUTOINCREMENT, product_name TEXT NOT NULL, date TEXT NOT NULL, quantity REAL NOT NULL, cost REAL NOT NULL, currency TEXT NOT NULL, exchange_rate REAL NOT NULL DEFAULT 0)");
        $legacy->exec("INSERT INTO products(name) VALUES ('Queso')");
        $legacy->exec("INSERT INTO productions(product_name, date, quantity, cost, currency, exchange_rate) VALUES ('Queso', '2026-11-27', 2, 4, 'USD', 0)");
        initializeSqliteSchema($legacy);
        $legacyProduction = $legacy->query('SELECT quantity, cost, milk_quantity FROM productions')->fetch();
        if (!$legacyProduction || (float)$legacyProduction['quantity'] !== 2.0 || (float)$legacyProduction['cost'] !== 4.0 || (float)$legacyProduction['milk_quantity'] !== 0.0) {
            throw new RuntimeException('La migración debe preservar las producciones existentes y agregar leche consumida en cero.');
        }

        fwrite(STDOUT, "production-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/api.php';