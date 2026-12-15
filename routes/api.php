<?php
declare(strict_types=1);

use App\Http\Controllers\ApiController;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use function Faslatam\PsrFramework\send_response;

require_once dirname(__DIR__) . '/vendor/autoload.php';

$request = ServerRequest::fromGlobals();
$responseFactory = new HttpFactory();
$controller = new ApiController($responseFactory);
$response = $controller->handle($request);

send_response($response);