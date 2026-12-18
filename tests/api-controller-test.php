<?php
declare(strict_types=1);

use App\Http\Controllers\ApiController;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;

putenv('BODEGA_DB_PATH=:memory:');
require dirname(__DIR__) . '/vendor/autoload.php';

ini_set('session.use_strict_mode', '0');
$controller = new ApiController(new HttpFactory());
$request = (new ServerRequest('GET', 'http://localhost/routes/api.php'))->withQueryParams(['action' => 'status']);
$response = $controller->handle($request);
$body = json_decode((string)$response->getBody(), true);

if (ini_get('session.use_strict_mode') !== '1') {
    throw new RuntimeException('El controlador de API debe habilitar el modo estricto de sesiones.');
}
$expectedLogFile = dirname(__DIR__) . '/storage/logs/bodega.log';
if (ini_get('error_log') !== $expectedLogFile) {
    throw new RuntimeException('El controlador de API debe guardar los registros en storage/logs/bodega.log.');
}
if (!is_file($expectedLogFile)) {
    $testLogMessage = 'Bodega API log test ' . bin2hex(random_bytes(8));
    error_log($testLogMessage);
    $logContents = file_get_contents($expectedLogFile);
    if (!is_string($logContents) || !str_contains($logContents, $testLogMessage)) {
        if (is_file($expectedLogFile)) {
            unlink($expectedLogFile);
        }
        throw new RuntimeException('Los registros de API deben escribirse en storage/logs/bodega.log.');
    }
    unlink($expectedLogFile);
}
if ($response->getStatusCode() !== 200 || !str_starts_with($response->getHeaderLine('Content-Type'), 'application/json')) {
    throw new RuntimeException('El controlador de API debe devolver una respuesta JSON PSR-7.');
}
if (!is_array($body) || !array_key_exists('setup_required', $body) || !array_key_exists('authenticated', $body)) {
    throw new RuntimeException('La acción de estado debe conservar su formato JSON actual.');
}

session_destroy();