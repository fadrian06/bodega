<?php
declare(strict_types=1);

use App\Http\Controllers\IndexController;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use function Faslatam\PsrFramework\send_response;

require __DIR__ . '/vendor/autoload.php';

$request = ServerRequest::fromGlobals();
$responseFactory = new HttpFactory();
$controller = new IndexController($responseFactory);
$response = $controller->handle($request);

send_response($response);