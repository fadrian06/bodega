<?php
declare(strict_types=1);

$cookiePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') ?: '/';
session_name('bodega_session');
session_set_cookie_params([
    'lifetime' => 0,
    'path' => $cookiePath,
    'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
]);
session_start();

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

final class ApiException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}

function respond(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function db(): PDO
{
    static $pdo;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $databasePath = getenv('BODEGA_DB_PATH') ?: __DIR__ . '/storage/bodega.sqlite';
    $pdo = new PDO('sqlite:' . $databasePath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec(<<<'SQL'
        CREATE TABLE IF NOT EXISTS users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            email TEXT NOT NULL COLLATE NOCASE UNIQUE,
            password_hash TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS businesses (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            rif TEXT NOT NULL,
            logo_mime TEXT,
            logo_data BLOB,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS clients (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nickname TEXT NOT NULL UNIQUE COLLATE NOCASE,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS products (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL UNIQUE COLLATE NOCASE,
            price_usd REAL NOT NULL DEFAULT 0,
            stock REAL NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS purchases (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            code TEXT NOT NULL UNIQUE COLLATE NOCASE,
            business_id INTEGER NOT NULL REFERENCES businesses(id) ON DELETE RESTRICT,
            purchase_date TEXT NOT NULL,
            purchase_time TEXT NOT NULL,
            exchange_rate REAL NOT NULL,
            customer_name TEXT NOT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS purchase_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            purchase_id INTEGER NOT NULL REFERENCES purchases(id) ON DELETE CASCADE,
            description TEXT NOT NULL,
            quantity REAL NOT NULL,
            subtotal REAL NOT NULL,
            currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS'))
        );
        CREATE TABLE IF NOT EXISTS purchase_payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            purchase_id INTEGER NOT NULL REFERENCES purchases(id) ON DELETE CASCADE,
            amount REAL NOT NULL,
            currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS')),
            exchange_rate REAL NOT NULL,
            paid_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS fiados (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            client_id INTEGER NOT NULL REFERENCES clients(id) ON DELETE RESTRICT,
            fiado_date TEXT NOT NULL,
            note TEXT NOT NULL DEFAULT '',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE TABLE IF NOT EXISTS fiado_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            fiado_id INTEGER NOT NULL REFERENCES fiados(id) ON DELETE CASCADE,
            product_id INTEGER REFERENCES products(id) ON DELETE SET NULL,
            description TEXT NOT NULL,
            quantity REAL NOT NULL,
            unit_price_usd REAL NOT NULL
        );
        CREATE TABLE IF NOT EXISTS fiado_payments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            fiado_id INTEGER NOT NULL REFERENCES fiados(id) ON DELETE CASCADE,
            amount REAL NOT NULL,
            currency TEXT NOT NULL CHECK(currency IN ('USD', 'BS')),
            exchange_rate REAL NOT NULL,
            paid_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        );
        CREATE INDEX IF NOT EXISTS idx_purchases_date ON purchases(purchase_date);
        CREATE INDEX IF NOT EXISTS idx_fiados_date ON fiados(fiado_date);
        SQL);

    return $pdo;
}

function input(): array
{
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (str_contains($contentType, 'application/json')) {
        $decoded = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($decoded)) {
            throw new ApiException('El contenido enviado no es válido.');
        }
        return $decoded;
    }
    return $_POST;
}

function text(array $data, string $key, int $maxLength = 180, bool $required = true): string
{
    $value = trim((string)($data[$key] ?? ''));
    if ($required && $value === '') {
        throw new ApiException('Completa todos los campos obligatorios.');
    }
    if (mb_strlen($value) > $maxLength) {
        throw new ApiException('Uno de los campos supera el máximo permitido.');
    }
    return $value;
}

function numberValue(array $data, string $key, float $minimum, ?float $maximum = null): float
{
    $raw = $data[$key] ?? null;
    if (!is_numeric($raw)) {
        throw new ApiException('Revisa los valores numéricos ingresados.');
    }
    $value = (float)$raw;
    if (!is_finite($value) || $value < $minimum || ($maximum !== null && $value > $maximum)) {
        throw new ApiException('Uno de los valores numéricos está fuera del rango permitido.');
    }
    return $value;
}

function validDate(array $data, string $key): string
{
    $value = text($data, $key, 10);
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    if (!$date || $date->format('Y-m-d') !== $value) {
        throw new ApiException('La fecha indicada no es válida.');
    }
    return $value;
}

function requireAuth(): void
{
    if (empty($_SESSION['user_id'])) {
        throw new ApiException('Tu sesión ha expirado. Inicia sesión nuevamente.', 401);
    }
}

function verifyCsrf(): void
{
    $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($token) || empty($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $token)) {
        throw new ApiException('La sesión de seguridad expiró. Recarga la página e inténtalo otra vez.', 419);
    }
}

function makeCsrf(): string
{
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

function publicUser(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT id, name, email FROM users WHERE id = ?');
    $stmt->execute([$id]);
    $user = $stmt->fetch();
    return $user ?: null;
}

function dashboardData(PDO $pdo): array
{
    $businesses = $pdo->query('SELECT id, name, rif, logo_mime IS NOT NULL AS has_logo FROM businesses ORDER BY name')->fetchAll();
    $clients = $pdo->query('SELECT id, nickname FROM clients ORDER BY nickname')->fetchAll();
    $products = $pdo->query('SELECT id, name, price_usd, stock FROM products ORDER BY name')->fetchAll();
    $users = $pdo->query('SELECT id, name, email, created_at FROM users ORDER BY name')->fetchAll();

    $purchases = $pdo->query(<<<'SQL'
        SELECT p.id, p.code, p.business_id, b.name AS business_name, p.purchase_date,
               p.purchase_time, p.exchange_rate, p.customer_name
        FROM purchases p JOIN businesses b ON b.id = p.business_id
        ORDER BY p.purchase_date DESC, p.purchase_time DESC, p.id DESC
        SQL)->fetchAll();
    $purchaseIndex = [];
    foreach ($purchases as $index => &$purchase) {
        $purchase['items'] = [];
        $purchase['payments'] = [];
        $purchase['total_usd'] = 0.0;
        $purchase['paid_usd'] = 0.0;
        $purchaseIndex[(int)$purchase['id']] = $index;
    }
    unset($purchase);

    $items = $pdo->query('SELECT * FROM purchase_items ORDER BY id')->fetchAll();
    foreach ($items as $item) {
        $purchaseId = (int)$item['purchase_id'];
        if (!isset($purchaseIndex[$purchaseId])) {
            continue;
        }
        $rate = (float)$purchases[$purchaseIndex[$purchaseId]]['exchange_rate'];
        $subtotalUsd = $item['currency'] === 'BS' ? (float)$item['subtotal'] / $rate : (float)$item['subtotal'];
        $item['unit_cost_usd'] = $item['quantity'] > 0 ? $subtotalUsd / (float)$item['quantity'] : 0;
        $purchases[$purchaseIndex[$purchaseId]]['total_usd'] += $subtotalUsd;
        $purchases[$purchaseIndex[$purchaseId]]['items'][] = $item;
    }
    foreach ($pdo->query('SELECT * FROM purchase_payments ORDER BY paid_at DESC, id DESC')->fetchAll() as $payment) {
        $purchaseId = (int)$payment['purchase_id'];
        if (!isset($purchaseIndex[$purchaseId])) {
            continue;
        }
        $payment['amount_usd'] = $payment['currency'] === 'BS'
            ? (float)$payment['amount'] / (float)$payment['exchange_rate']
            : (float)$payment['amount'];
        $purchases[$purchaseIndex[$purchaseId]]['paid_usd'] += $payment['amount_usd'];
        $purchases[$purchaseIndex[$purchaseId]]['payments'][] = $payment;
    }
    foreach ($purchases as &$purchase) {
        $purchase['total_usd'] = round($purchase['total_usd'], 2);
        $purchase['paid_usd'] = round($purchase['paid_usd'], 2);
        $purchase['balance_usd'] = round($purchase['total_usd'] - $purchase['paid_usd'], 2);
    }
    unset($purchase);

    $fiados = $pdo->query(<<<'SQL'
        SELECT f.id, f.client_id, c.nickname AS client_name, f.fiado_date, f.note
        FROM fiados f JOIN clients c ON c.id = f.client_id
        ORDER BY f.fiado_date DESC, f.id DESC
        SQL)->fetchAll();
    $fiadoIndex = [];
    foreach ($fiados as $index => &$fiado) {
        $fiado['items'] = [];
        $fiado['payments'] = [];
        $fiado['total_usd'] = 0.0;
        $fiado['paid_usd'] = 0.0;
        $fiadoIndex[(int)$fiado['id']] = $index;
    }
    unset($fiado);
    foreach ($pdo->query('SELECT * FROM fiado_items ORDER BY id')->fetchAll() as $item) {
        $fiadoId = (int)$item['fiado_id'];
        if (!isset($fiadoIndex[$fiadoId])) {
            continue;
        }
        $item['subtotal_usd'] = (float)$item['quantity'] * (float)$item['unit_price_usd'];
        $fiados[$fiadoIndex[$fiadoId]]['total_usd'] += $item['subtotal_usd'];
        $fiados[$fiadoIndex[$fiadoId]]['items'][] = $item;
    }
    foreach ($pdo->query('SELECT * FROM fiado_payments ORDER BY paid_at DESC, id DESC')->fetchAll() as $payment) {
        $fiadoId = (int)$payment['fiado_id'];
        if (!isset($fiadoIndex[$fiadoId])) {
            continue;
        }
        $payment['amount_usd'] = $payment['currency'] === 'BS'
            ? (float)$payment['amount'] / (float)$payment['exchange_rate']
            : (float)$payment['amount'];
        $fiados[$fiadoIndex[$fiadoId]]['paid_usd'] += $payment['amount_usd'];
        $fiados[$fiadoIndex[$fiadoId]]['payments'][] = $payment;
    }
    foreach ($fiados as &$fiado) {
        $fiado['total_usd'] = round($fiado['total_usd'], 2);
        $fiado['paid_usd'] = round($fiado['paid_usd'], 2);
        $fiado['balance_usd'] = round($fiado['total_usd'] - $fiado['paid_usd'], 2);
    }
    unset($fiado);

    return compact('businesses', 'clients', 'products', 'users', 'purchases', 'fiados');
}

function currency(array $data, string $key = 'currency'): string
{
    $value = strtoupper(text($data, $key, 3));
    if (!in_array($value, ['USD', 'BS'], true)) {
        throw new ApiException('Selecciona una moneda válida.');
    }
    return $value;
}

function saveBusiness(PDO $pdo, array $data): int
{
    $id = (int)($data['id'] ?? 0);
    $name = text($data, 'name');
    $rif = text($data, 'rif', 40);
    $upload = $_FILES['logo'] ?? null;
    $logoData = null;
    $logoMime = null;
    if (is_array($upload) && ($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if (($upload['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK || (int)$upload['size'] > 2 * 1024 * 1024) {
            throw new ApiException('El logo no se pudo cargar o supera los 2 MB.');
        }
        $image = @getimagesize($upload['tmp_name']);
        $logoMime = $image['mime'] ?? '';
        if (!$image || !in_array($logoMime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new ApiException('El logo debe ser una imagen PNG, JPG o WEBP.');
        }
        $logoData = file_get_contents($upload['tmp_name']);
        if ($logoData === false) {
            throw new ApiException('No fue posible leer el logo.');
        }
    }

    if ($id > 0) {
        $current = $pdo->prepare('SELECT id FROM businesses WHERE id = ?');
        $current->execute([$id]);
        if (!$current->fetch()) {
            throw new ApiException('El proveedor ya no existe.', 404);
        }
        if ($logoData !== null) {
            $stmt = $pdo->prepare('UPDATE businesses SET name = ?, rif = ?, logo_mime = ?, logo_data = ? WHERE id = ?');
            $stmt->bindValue(1, $name);
            $stmt->bindValue(2, $rif);
            $stmt->bindValue(3, $logoMime);
            $stmt->bindValue(4, $logoData, PDO::PARAM_LOB);
            $stmt->bindValue(5, $id, PDO::PARAM_INT);
            $stmt->execute();
        } elseif (($data['remove_logo'] ?? '') === '1') {
            $stmt = $pdo->prepare('UPDATE businesses SET name = ?, rif = ?, logo_mime = NULL, logo_data = NULL WHERE id = ?');
            $stmt->execute([$name, $rif, $id]);
        } else {
            $stmt = $pdo->prepare('UPDATE businesses SET name = ?, rif = ? WHERE id = ?');
            $stmt->execute([$name, $rif, $id]);
        }
        return $id;
    }

    if ($logoData !== null) {
        $stmt = $pdo->prepare('INSERT INTO businesses(name, rif, logo_mime, logo_data) VALUES (?, ?, ?, ?)');
        $stmt->bindValue(1, $name);
        $stmt->bindValue(2, $rif);
        $stmt->bindValue(3, $logoMime);
        $stmt->bindValue(4, $logoData, PDO::PARAM_LOB);
        $stmt->execute();
    } else {
        $stmt = $pdo->prepare('INSERT INTO businesses(name, rif) VALUES (?, ?)');
        $stmt->execute([$name, $rif]);
    }
    return (int)$pdo->lastInsertId();
}

function saveUser(PDO $pdo, array $data): int
{
    $id = (int)($data['id'] ?? 0);
    $name = text($data, 'name');
    $email = strtolower(text($data, 'email', 180));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/@gmail\.com$/i', $email)) {
        throw new ApiException('Ingresa una dirección válida de Gmail.');
    }
    $password = (string)($data['password'] ?? '');
    if ($id > 0) {
        if ($password !== '' && mb_strlen($password) < 8) {
            throw new ApiException('La contraseña debe tener al menos 8 caracteres.');
        }
        if ($password !== '') {
            $stmt = $pdo->prepare('UPDATE users SET name = ?, email = ?, password_hash = ? WHERE id = ?');
            $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $id]);
        } else {
            $stmt = $pdo->prepare('UPDATE users SET name = ?, email = ? WHERE id = ?');
            $stmt->execute([$name, $email, $id]);
        }
        if ($stmt->rowCount() === 0 && !publicUser($pdo, $id)) {
            throw new ApiException('El usuario ya no existe.', 404);
        }
        return $id;
    }
    if (mb_strlen($password) < 8) {
        throw new ApiException('La contraseña debe tener al menos 8 caracteres.');
    }
    $stmt = $pdo->prepare('INSERT INTO users(name, email, password_hash) VALUES (?, ?, ?)');
    $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
    return (int)$pdo->lastInsertId();
}

function savePurchase(PDO $pdo, array $data): int
{
    $id = (int)($data['id'] ?? 0);
    $code = text($data, 'code', 60);
    $businessId = (int)($data['business_id'] ?? 0);
    $date = validDate($data, 'purchase_date');
    $time = text($data, 'purchase_time', 5);
    if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time)) {
        throw new ApiException('La hora indicada no es válida.');
    }
    $rate = numberValue($data, 'exchange_rate', 0.000001);
    $customer = text($data, 'customer_name');
    $items = $data['items'] ?? [];
    if (!is_array($items) || count($items) < 1 || count($items) > 100) {
        throw new ApiException('Agrega al menos un producto a la compra.');
    }
    $business = $pdo->prepare('SELECT id FROM businesses WHERE id = ?');
    $business->execute([$businessId]);
    if (!$business->fetch()) {
        throw new ApiException('Selecciona un proveedor válido.');
    }
    $pdo->beginTransaction();
    try {
        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE purchases SET code = ?, business_id = ?, purchase_date = ?, purchase_time = ?, exchange_rate = ?, customer_name = ? WHERE id = ?');
            $stmt->execute([$code, $businessId, $date, $time, $rate, $customer, $id]);
            if ($stmt->rowCount() === 0) {
                $exists = $pdo->prepare('SELECT id FROM purchases WHERE id = ?');
                $exists->execute([$id]);
                if (!$exists->fetch()) {
                    throw new ApiException('La compra ya no existe.', 404);
                }
            }
            $pdo->prepare('DELETE FROM purchase_items WHERE purchase_id = ?')->execute([$id]);
        } else {
            $stmt = $pdo->prepare('INSERT INTO purchases(code, business_id, purchase_date, purchase_time, exchange_rate, customer_name) VALUES (?, ?, ?, ?, ?, ?)');
            $stmt->execute([$code, $businessId, $date, $time, $rate, $customer]);
            $id = (int)$pdo->lastInsertId();
        }
        $insert = $pdo->prepare('INSERT INTO purchase_items(purchase_id, description, quantity, subtotal, currency) VALUES (?, ?, ?, ?, ?)');
        foreach ($items as $item) {
            if (!is_array($item)) {
                throw new ApiException('Hay un producto de compra inválido.');
            }
            $insert->execute([
                $id,
                text($item, 'description', 180),
                numberValue($item, 'quantity', 0.000001),
                numberValue($item, 'subtotal', 0),
                currency($item),
            ]);
        }
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function saveFiado(PDO $pdo, array $data): int
{
    $id = (int)($data['id'] ?? 0);
    $clientId = (int)($data['client_id'] ?? 0);
    $date = validDate($data, 'fiado_date');
    $note = text($data, 'note', 500, false);
    $items = $data['items'] ?? [];
    if (!is_array($items) || count($items) < 1 || count($items) > 100) {
        throw new ApiException('Agrega al menos un producto al fiao.');
    }
    $client = $pdo->prepare('SELECT id FROM clients WHERE id = ?');
    $client->execute([$clientId]);
    if (!$client->fetch()) {
        throw new ApiException('Selecciona un cliente válido.');
    }
    $normalizedItems = [];
    foreach ($items as $item) {
        if (!is_array($item)) {
            throw new ApiException('Hay un producto fiado inválido.');
        }
        $productId = (int)($item['product_id'] ?? 0);
        $normalizedItems[] = [
            'product_id' => $productId > 0 ? $productId : null,
            'description' => text($item, 'description', 180),
            'quantity' => numberValue($item, 'quantity', 0.000001),
            'unit_price_usd' => numberValue($item, 'unit_price_usd', 0.000001),
        ];
    }

    $pdo->beginTransaction();
    try {
        if ($id > 0) {
            $stmt = $pdo->prepare('UPDATE fiados SET client_id = ?, fiado_date = ?, note = ? WHERE id = ?');
            $stmt->execute([$clientId, $date, $note, $id]);
            if ($stmt->rowCount() === 0) {
                $exists = $pdo->prepare('SELECT id FROM fiados WHERE id = ?');
                $exists->execute([$id]);
                if (!$exists->fetch()) {
                    throw new ApiException('El fiao ya no existe.', 404);
                }
            }
            $oldItems = $pdo->prepare('SELECT product_id, quantity FROM fiado_items WHERE fiado_id = ?');
            $oldItems->execute([$id]);
            foreach ($oldItems->fetchAll() as $oldItem) {
                if ($oldItem['product_id'] !== null) {
                    $pdo->prepare('UPDATE products SET stock = stock + ? WHERE id = ?')->execute([$oldItem['quantity'], $oldItem['product_id']]);
                }
            }
            $pdo->prepare('DELETE FROM fiado_items WHERE fiado_id = ?')->execute([$id]);
        } else {
            $stmt = $pdo->prepare('INSERT INTO fiados(client_id, fiado_date, note) VALUES (?, ?, ?)');
            $stmt->execute([$clientId, $date, $note]);
            $id = (int)$pdo->lastInsertId();
        }

        $insert = $pdo->prepare('INSERT INTO fiado_items(fiado_id, product_id, description, quantity, unit_price_usd) VALUES (?, ?, ?, ?, ?)');
        foreach ($normalizedItems as $item) {
            if ($item['product_id'] !== null) {
                $stock = $pdo->prepare('SELECT stock FROM products WHERE id = ?');
                $stock->execute([$item['product_id']]);
                $available = $stock->fetchColumn();
                if ($available === false) {
                    throw new ApiException('Uno de los productos seleccionados ya no existe.');
                }
                if ((float)$available + 0.0000001 < $item['quantity']) {
                    throw new ApiException('No hay existencias suficientes de ' . $item['description'] . '.');
                }
                $pdo->prepare('UPDATE products SET stock = stock - ? WHERE id = ?')->execute([$item['quantity'], $item['product_id']]);
            }
            $insert->execute([$id, $item['product_id'], $item['description'], $item['quantity'], $item['unit_price_usd']]);
        }
        $pdo->commit();
        return $id;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
}

function savePayment(PDO $pdo, string $entity, array $data): int
{
    if (!in_array($entity, ['purchase', 'fiado'], true)) {
        throw new ApiException('El tipo de pago no es válido.');
    }
    $parentId = (int)($data[$entity . '_id'] ?? 0);
    $amount = numberValue($data, 'amount', 0.000001);
    $currency = currency($data);
    $rate = numberValue($data, 'exchange_rate', 0.000001);
    $parentTable = $entity === 'purchase' ? 'purchases' : 'fiados';
    $paymentTable = $entity === 'purchase' ? 'purchase_payments' : 'fiado_payments';
    $exists = $pdo->prepare("SELECT id FROM {$parentTable} WHERE id = ?");
    $exists->execute([$parentId]);
    if (!$exists->fetch()) {
        throw new ApiException('El registro asociado ya no existe.', 404);
    }
    $stmt = $pdo->prepare("INSERT INTO {$paymentTable}({$entity}_id, amount, currency, exchange_rate) VALUES (?, ?, ?, ?)");
    $stmt->execute([$parentId, $amount, $currency, $rate]);
    return (int)$pdo->lastInsertId();
}

function saveEntity(PDO $pdo, string $entity, array $data): int
{
    switch ($entity) {
        case 'business':
            return saveBusiness($pdo, $data);
        case 'user':
            return saveUser($pdo, $data);
        case 'purchase':
            return savePurchase($pdo, $data);
        case 'fiado':
            return saveFiado($pdo, $data);
        case 'client':
            $id = (int)($data['id'] ?? 0);
            $nickname = text($data, 'nickname', 80);
            if ($id > 0) {
                $stmt = $pdo->prepare('UPDATE clients SET nickname = ? WHERE id = ?');
                $stmt->execute([$nickname, $id]);
                if ($stmt->rowCount() === 0) {
                    $exists = $pdo->prepare('SELECT id FROM clients WHERE id = ?');
                    $exists->execute([$id]);
                    if (!$exists->fetch()) {
                        throw new ApiException('El cliente ya no existe.', 404);
                    }
                }
                return $id;
            }
            $stmt = $pdo->prepare('INSERT INTO clients(nickname) VALUES (?)');
            $stmt->execute([$nickname]);
            return (int)$pdo->lastInsertId();
        case 'product':
            $id = (int)($data['id'] ?? 0);
            $name = text($data, 'name');
            $price = numberValue($data, 'price_usd', 0);
            $stock = numberValue($data, 'stock', 0);
            if ($id > 0) {
                $stmt = $pdo->prepare('UPDATE products SET name = ?, price_usd = ?, stock = ? WHERE id = ?');
                $stmt->execute([$name, $price, $stock, $id]);
                if ($stmt->rowCount() === 0) {
                    $exists = $pdo->prepare('SELECT id FROM products WHERE id = ?');
                    $exists->execute([$id]);
                    if (!$exists->fetch()) {
                        throw new ApiException('El producto ya no existe.', 404);
                    }
                }
                return $id;
            }
            $stmt = $pdo->prepare('INSERT INTO products(name, price_usd, stock) VALUES (?, ?, ?)');
            $stmt->execute([$name, $price, $stock]);
            return (int)$pdo->lastInsertId();
        default:
            throw new ApiException('El tipo de registro solicitado no es válido.', 404);
    }
}

function deleteEntity(PDO $pdo, string $entity, int $id): void
{
    if ($id < 1) {
        throw new ApiException('El registro seleccionado no es válido.');
    }
    if ($entity === 'user') {
        if ($id === (int)$_SESSION['user_id']) {
            throw new ApiException('No puedes eliminar el usuario con el que tienes la sesión abierta.');
        }
        if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() <= 1) {
            throw new ApiException('Debe existir al menos un usuario administrador.');
        }
        $table = 'users';
    } elseif ($entity === 'business') {
        $table = 'businesses';
    } elseif ($entity === 'client') {
        $table = 'clients';
    } elseif ($entity === 'product') {
        $table = 'products';
    } elseif ($entity === 'purchase') {
        $table = 'purchases';
    } elseif ($entity === 'fiado') {
        $pdo->beginTransaction();
        try {
            $items = $pdo->prepare('SELECT product_id, quantity FROM fiado_items WHERE fiado_id = ?');
            $items->execute([$id]);
            foreach ($items->fetchAll() as $item) {
                if ($item['product_id'] !== null) {
                    $pdo->prepare('UPDATE products SET stock = stock + ? WHERE id = ?')->execute([$item['quantity'], $item['product_id']]);
                }
            }
            $stmt = $pdo->prepare('DELETE FROM fiados WHERE id = ?');
            $stmt->execute([$id]);
            if ($stmt->rowCount() === 0) {
                throw new ApiException('El registro ya no existe.', 404);
            }
            $pdo->commit();
            return;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    } else {
        throw new ApiException('El tipo de registro solicitado no es válido.', 404);
    }
    $stmt = $pdo->prepare("DELETE FROM {$table} WHERE id = ?");
    $stmt->execute([$id]);
    if ($stmt->rowCount() === 0) {
        throw new ApiException('El registro ya no existe.', 404);
    }
}

try {
    $pdo = db();
    $action = (string)($_GET['action'] ?? 'data');
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($action === 'status' && $method === 'GET') {
        $userCount = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $user = !empty($_SESSION['user_id']) ? publicUser($pdo, (int)$_SESSION['user_id']) : null;
        if (!$user) {
            unset($_SESSION['user_id']);
        }
        respond([
            'setup_required' => $userCount === 0,
            'authenticated' => $user !== null,
            'user' => $user,
            'csrf' => $user ? makeCsrf() : null,
        ]);
    }

    if ($action === 'setup' && $method === 'POST') {
        if ((int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() !== 0) {
            throw new ApiException('La configuración inicial ya fue completada.', 409);
        }
        $data = input();
        $name = text($data, 'name');
        $email = strtolower(text($data, 'email', 180));
        $password = (string)($data['password'] ?? '');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !preg_match('/@gmail\.com$/i', $email)) {
            throw new ApiException('Ingresa una dirección válida de Gmail.');
        }
        if (mb_strlen($password) < 8) {
            throw new ApiException('La contraseña debe tener al menos 8 caracteres.');
        }
        $stmt = $pdo->prepare('INSERT INTO users(name, email, password_hash) VALUES (?, ?, ?)');
        $stmt->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT)]);
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$pdo->lastInsertId();
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        respond(['ok' => true, 'csrf' => $_SESSION['csrf'], 'user' => publicUser($pdo, (int)$_SESSION['user_id'])], 201);
    }

    if ($action === 'login' && $method === 'POST') {
        $data = input();
        $email = strtolower(text($data, 'email', 180));
        $password = (string)($data['password'] ?? '');
        $stmt = $pdo->prepare('SELECT id, password_hash FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $record = $stmt->fetch();
        if (!$record || !password_verify($password, $record['password_hash'])) {
            throw new ApiException('El correo o la contraseña no son correctos.', 401);
        }
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$record['id'];
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
        respond(['ok' => true, 'csrf' => $_SESSION['csrf'], 'user' => publicUser($pdo, (int)$record['id'])]);
    }

    if ($action === 'logout' && $method === 'POST') {
        requireAuth();
        verifyCsrf();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
        respond(['ok' => true]);
    }

    requireAuth();
    if ($action === 'logo' && $method === 'GET') {
        $stmt = $pdo->prepare('SELECT logo_mime, logo_data FROM businesses WHERE id = ?');
        $stmt->execute([(int)($_GET['id'] ?? 0)]);
        $logo = $stmt->fetch();
        if (!$logo || !$logo['logo_data']) {
            http_response_code(404);
            exit;
        }
        header('Content-Type: ' . $logo['logo_mime']);
        header('Cache-Control: private, max-age=3600');
        echo $logo['logo_data'];
        exit;
    }
    if ($action === 'data' && $method === 'GET') {
        respond(['data' => dashboardData($pdo), 'user' => publicUser($pdo, (int)$_SESSION['user_id']), 'csrf' => makeCsrf()]);
    }

    if ($method !== 'POST') {
        throw new ApiException('La acción solicitada no existe.', 404);
    }
    verifyCsrf();
    $data = input();
    if ($action === 'save') {
        $entity = (string)($_GET['entity'] ?? '');
        $id = saveEntity($pdo, $entity, $data);
        respond(['ok' => true, 'id' => $id], 201);
    }
    if ($action === 'payment') {
        $id = savePayment($pdo, (string)($_GET['entity'] ?? ''), $data);
        respond(['ok' => true, 'id' => $id], 201);
    }
    if ($action === 'delete') {
        deleteEntity($pdo, (string)($_GET['entity'] ?? ''), (int)($data['id'] ?? 0));
        respond(['ok' => true]);
    }
    if ($action === 'delete_payment') {
        $entity = (string)($_GET['entity'] ?? '');
        if (!in_array($entity, ['purchase', 'fiado'], true)) {
            throw new ApiException('El tipo de pago no es válido.');
        }
        $table = $entity === 'purchase' ? 'purchase_payments' : 'fiado_payments';
        $stmt = $pdo->prepare("DELETE FROM {$table} WHERE id = ?");
        $stmt->execute([(int)($data['id'] ?? 0)]);
        if ($stmt->rowCount() === 0) {
            throw new ApiException('El pago ya no existe.', 404);
        }
        respond(['ok' => true]);
    }

    throw new ApiException('La acción solicitada no existe.', 404);
} catch (ApiException $error) {
    respond(['error' => $error->getMessage()], $error->status);
} catch (PDOException $error) {
    $message = str_contains($error->getMessage(), 'UNIQUE constraint failed')
        ? 'Ya existe un registro con ese nombre, correo o identificador.'
        : (str_contains($error->getMessage(), 'FOREIGN KEY constraint failed')
            ? 'No se puede eliminar porque este registro está relacionado con otros datos.'
            : 'No se pudo guardar la información. Verifica los datos e inténtalo de nuevo.');
    error_log('Bodega database error: ' . $error->getMessage());
    respond(['error' => $message], 422);
} catch (Throwable $error) {
    error_log('Bodega API error: ' . $error->getMessage());
    respond(['error' => 'Ocurrió un error inesperado. Inténtalo de nuevo.'], 500);
}