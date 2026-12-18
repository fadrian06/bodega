<?php
declare(strict_types=1);

namespace App\Http\Controllers;

use App\ApiException;
use App\ApiResponseException;
use Throwable;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class ApiController implements RequestHandlerInterface
{
    public function __construct(private ResponseFactoryInterface $responseFactory)
    {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $this->configureErrorLog();
        $cookiePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') ?: '/';
        session_name('bodega_session');
        session_set_cookie_params([
            'path' => $cookiePath,
            'secure' => isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        ini_set('session.use_strict_mode', '1');
        session_start();

        try {
            $response = $this->dispatch($request);
        } catch (ApiResponseException $result) {
            $response = $this->createResponse($result);
        } catch (Throwable $error) {
            error_log('Bodega API error: ' . $error->getMessage());
            $response = $this->createResponse(new ApiResponseException([
                'error' => 'Ocurrió un error inesperado. Inténtalo de nuevo.',
            ], 500));
        }

        return $response
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'no-store');
    }

    private function configureErrorLog(): void
    {
        $logDirectory = dirname(__DIR__, 3) . '/storage/logs';
        if (!is_dir($logDirectory) && !@mkdir($logDirectory, 0775, true) && !is_dir($logDirectory)) {
            return;
        }

        ini_set('error_log', $logDirectory . '/bodega.log');
    }

    private function dispatch(ServerRequestInterface $request): ResponseInterface
    {
        $query = $request->getQueryParams();
        $action = (string)($query['action'] ?? 'data');
        $method = $request->getMethod();

        try {
            $pdo = db();

            if ($action === 'status' && $method === 'GET') {
                $userCount = (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
                $user = !empty($_SESSION['user_email']) ? publicUser($pdo, (string)$_SESSION['user_email'], $_SESSION['google_profile'] ?? []) : null;
                if (!$user || (int)$user['is_active'] !== 1) {
                    unset($_SESSION['user_id'], $_SESSION['user_email'], $_SESSION['google_profile'], $_SESSION['csrf']);
                    $user = null;
                }
                $googleNonce = !$user && googleClientId() !== ''
                    ? ($_SESSION['google_nonce'] ??= bin2hex(random_bytes(32)))
                    : null;
                respond([
                    'setup_required' => $userCount === 0,
                    'authenticated' => $user !== null,
                    'user' => $user,
                    'brand_name' => getBrandName($pdo),
                    'exchange_rate' => getExchangeRate($pdo),
                    'csrf' => $user ? makeCsrf() : null,
                    'google_client_id' => googleClientId(),
                    'google_nonce' => $googleNonce,
                ]);
            }

            if ($action === 'google_login' && $method === 'POST') {
                $data = input();
                $identity = verifyGoogleCredential((string)($data['credential'] ?? ''), (string)($_SESSION['google_nonce'] ?? ''));
                $userEmail = resolveGoogleUser($pdo, $identity);
                session_regenerate_id(true);
                unset($_SESSION['google_nonce']);
                unset($_SESSION['user_id']);
                $_SESSION['user_email'] = $userEmail;
                $_SESSION['google_profile'] = ['name' => $identity['name'], 'avatar_url' => $identity['avatar_url']];
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
                respond(['ok' => true, 'csrf' => $_SESSION['csrf'], 'user' => publicUser($pdo, $userEmail, $_SESSION['google_profile'])]);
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

            requireActiveUser($pdo);
            if ($action === 'backup' && $method === 'GET') {
                requirePermission($pdo, 'settings');
                $contents = json_encode(createDatabaseBackup($pdo), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
                respond($contents, 200, [
                    'Content-Type' => 'application/json; charset=utf-8',
                    'Content-Disposition' => 'attachment; filename="bodega-respaldo-' . gmdate('Ymd-His') . '.json"',
                    'Content-Length' => (string)strlen($contents),
                ]);
            }
            if ($action === 'data' && $method === 'GET') {
                $permissions = userPermissions($pdo, (string)$_SESSION['user_email']);
                $data = filterDashboardData(dashboardData($pdo), $permissions);
                respond(['data' => $data, 'user' => publicUser($pdo, (string)$_SESSION['user_email'], $_SESSION['google_profile'] ?? []), 'brand_name' => getBrandName($pdo), 'exchange_rate' => getExchangeRate($pdo), 'csrf' => makeCsrf()]);
            }
            if ($action === 'product_movements' && $method === 'GET') {
                requirePermission($pdo, 'products');
                $productName = text(['product_id' => $query['product_id'] ?? ''], 'product_id', 180);
                respond(['history' => productStockMovements($pdo, $productName)]);
            }
            if ($action === 'combo_movements' && $method === 'GET') {
                requirePermission($pdo, 'combos');
                $comboName = text(['combo_id' => $query['combo_id'] ?? ''], 'combo_id', 180);
                $permissions = userPermissions($pdo, (string)$_SESSION['user_email']);
                $history = comboStockMovements($pdo, $comboName);
                respond(['history' => filterComboStockMovementsByPermissions($history, $permissions)]);
            }
            if ($action === 'fiado_report' && $method === 'GET') {
                requirePermission($pdo, 'fiados');
                respond(['report' => fiadoReceivablesReport($pdo, [
                    'from_date' => $query['from_date'] ?? null,
                    'to_date' => $query['to_date'] ?? null,
                ])]);
            }

            if ($method !== 'POST') {
                throw new ApiException('La acción solicitada no existe.', 404);
            }
            verifyCsrf();
            if ($action === 'restore_backup') {
                requirePermission($pdo, 'settings');
                $file = $_FILES['backup'] ?? null;
                if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    throw new ApiException('Selecciona un archivo de respaldo.');
                }
                if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null)
                    || !is_uploaded_file($file['tmp_name'])) {
                    throw new ApiException('No se pudo leer el archivo de respaldo.');
                }
                $fileSize = filesize($file['tmp_name']);
                if ($fileSize === false || $fileSize < 2 || $fileSize > 50 * 1024 * 1024) {
                    throw new ApiException('El archivo debe tener contenido y pesar como máximo 50 MB.');
                }
                $contents = file_get_contents($file['tmp_name']);
                if (!is_string($contents)) {
                    throw new ApiException('No se pudo leer el archivo de respaldo.');
                }
                try {
                    $backup = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    throw new ApiException('El archivo de respaldo no contiene un JSON válido.');
                }
                if (!is_array($backup)) {
                    throw new ApiException('El archivo de respaldo no tiene un formato válido.');
                }
                restoreDatabaseBackup($pdo, $backup);
                respond(['ok' => true]);
            }
            $data = input();
            if ($action === 'user_status') {
                requirePermission($pdo, 'users');
                if (!array_key_exists('is_active', $data) || !in_array($data['is_active'], [0, 1, '0', '1', false, true], true)) {
                    throw new ApiException('El estado de la cuenta no es válido.');
                }
                setUserActive($pdo, (string)($data['email'] ?? ''), in_array($data['is_active'], [1, '1', true], true));
                respond(['ok' => true]);
            }
            if ($action === 'combine_fiados') {
                requirePermission($pdo, 'fiados');
                $fiadoId = combineFiados($pdo, $data);
                respond(['ok' => true, 'id' => $fiadoId]);
            }
            if ($action === 'client_fiado_payment') {
                requirePermission($pdo, 'fiados');
                $paymentsAdded = saveClientFiadoPayment($pdo, $data);
                respond(['ok' => true, 'payments' => $paymentsAdded], 201);
            }
            if ($action === 'refresh_bcv_rate') {
                requirePermission($pdo, 'settings');
                $bcv = fetchBcvRate();
                $rate = saveExchangeRate($pdo, ['rate' => $bcv['rate']]);
                respond(['ok' => true, 'exchange_rate' => $rate, 'date' => $bcv['date']]);
            }
            if ($action === 'save') {
                $entity = (string)($query['entity'] ?? '');
                $permission = permissionForEntity($entity);
                if ($entity === 'user') {
                    $originalEmail = strtolower(trim((string)($data['original_email'] ?? '')));
                    $selfProfile = $originalEmail !== ''
                        && hash_equals(strtolower((string)$_SESSION['user_email']), $originalEmail)
                        && !array_key_exists('role_name', $data);
                    if (!$selfProfile) {
                        requirePermission($pdo, $permission);
                        if ($originalEmail === '' && !array_key_exists('role_name', $data)) {
                            throw new ApiException('Selecciona el rol del nuevo usuario.');
                        }
                        if (array_key_exists('role_name', $data)) {
                            ensureDelegatedPermissions($pdo, getRolePermissions($pdo, (string)$data['role_name']));
                        }
                    }
                } else {
                    requirePermission($pdo, $permission);
                }
                if ($entity === 'role') {
                    ensureDelegatedPermissions($pdo, is_array($data['permissions'] ?? null) ? $data['permissions'] : []);
                }
                if ($entity === 'production' && !empty($data['save_recipe'])) {
                    requirePermission($pdo, 'recipes');
                }
                $id = saveEntity($pdo, $entity, $data);
                respond(['ok' => true, 'id' => $id], 201);
            }
            if ($action === 'payment') {
                $entity = (string)($query['entity'] ?? '');
                requirePermission($pdo, permissionForEntity($entity));
                $id = savePayment($pdo, $entity, $data);
                respond(['ok' => true, 'id' => $id], 201);
            }
            if ($action === 'payments') {
                $entity = (string)($query['entity'] ?? '');
                requirePermission($pdo, permissionForEntity($entity));
                savePaymentBatch($pdo, $entity, $data);
                respond(['ok' => true], 201);
            }
            if ($action === 'delete') {
                $entity = (string)($query['entity'] ?? '');
                requirePermission($pdo, permissionForEntity($entity));
                deleteEntity($pdo, $entity, $data['id'] ?? 0, $data);
                respond(['ok' => true]);
            }
            if ($action === 'delete_payment') {
                $entity = (string)($query['entity'] ?? '');
                if (!in_array($entity, ['purchase', 'fiado', 'sale'], true)) {
                    throw new ApiException('El tipo de pago no es válido.');
                }
                requirePermission($pdo, permissionForEntity($entity));
                deletePayment($pdo, $entity, $data);
                respond(['ok' => true]);
            }

            throw new ApiException('La acción solicitada no existe.', 404);
        } catch (ApiResponseException $response) {
            throw $response;
        } catch (ApiException $error) {
            respond(['error' => $error->getMessage()], $error->status);
        } catch (\PDOException $error) {
            $driverCode = (int)($error->errorInfo[1] ?? 0);
            $message = str_contains($error->getMessage(), 'UNIQUE constraint failed') || $driverCode === 1062
                ? 'Ya existe un registro con ese nombre, correo o identificador.'
                : (str_contains($error->getMessage(), 'FOREIGN KEY constraint failed') || in_array($driverCode, [1451, 1452], true)
                    ? 'No se puede eliminar porque este registro está relacionado con otros datos.'
                    : 'No se pudo guardar la información. Verifica los datos e inténtalo de nuevo.');
            error_log('Bodega database error: ' . $error->getMessage());
            respond(['error' => $message], 422);
        } catch (Throwable $error) {
            error_log('Bodega API error: ' . $error->getMessage());
            respond(['error' => 'Ocurrió un error inesperado. Inténtalo de nuevo.'], 500);
        }
    }

    private function createResponse(ApiResponseException $result): ResponseInterface
    {
        $isJson = is_array($result->data);
        $body = $isJson
            ? json_encode($result->data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
            : $result->data;
        $response = $this->responseFactory->createResponse($result->status);
        if ($isJson) {
            $response = $response->withHeader('Content-Type', 'application/json; charset=utf-8');
        }
        foreach ($result->headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }
        $response->getBody()->write((string)$body);

        return $response;
    }
}