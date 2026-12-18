<?php
declare(strict_types=1);

use App\ApiException;

require __DIR__ . '/schema-test-helpers.php';

putenv('BODEGA_DB_PATH=:memory:');
putenv('GOOGLE_CLIENT_ID=test-client-id');
$_GET['action'] = 'status';
$_SERVER['REQUEST_METHOD'] = 'GET';
ob_start();

register_shutdown_function(static function (): void {
    $body = ob_get_level() > 0 ? ob_get_clean() : '';

    try {
        $status = json_decode((string)$body, true);
        if (!is_array($status) || empty($status['setup_required'])) {
            throw new RuntimeException('La API no respondió el estado inicial esperado.');
        }

        $pdo = db();
        $initialExchangeRate = $pdo->query("SELECT value FROM settings WHERE name = 'exchange_rate'")->fetchColumn();
        if ($initialExchangeRate !== false && (!is_numeric($initialExchangeRate) || (float)$initialExchangeRate <= 0)) {
            throw new RuntimeException('La tasa inicial guardada debe ser positiva.');
        }
        if (saveExchangeRate($pdo, ['rate' => '928,5454']) !== 928.5454
            || getExchangeRate($pdo) !== 928.5454) {
            throw new RuntimeException('La tasa ingresada con coma no se guardó correctamente.');
        }

        $bcv = parseBcvRateResponse('{"current":{"date":"2026-11-30","usd":928.5454}}');
        if ($bcv !== ['rate' => 928.5454, 'date' => '2026-11-30']) {
            throw new RuntimeException('No se pudo interpretar la respuesta del endpoint BCV.');
        }

        foreach (['not-json', '{"current":{"usd":0}}', '{"current":{"usd":"invalid"}}'] as $invalid) {
            try {
                parseBcvRateResponse($invalid);
                throw new RuntimeException('Se aceptó una respuesta BCV inválida.');
            } catch (ApiException $error) {
                if ($error->status !== 503) {
                    throw $error;
                }
            }
        }

        try {
            saveExchangeRate($pdo, ['rate' => '0']);
            throw new RuntimeException('Se aceptó una tasa manual cero.');
        } catch (ApiException) {
        }

        fwrite(STDOUT, "exchange-rate-test-passed\n");
    } catch (Throwable $error) {
        fwrite(STDERR, $error->getMessage() . "\n");
        exit(1);
    }
});

require dirname(__DIR__) . '/routes/api.php';