<?php
declare(strict_types=1);

$testFiles = glob(__DIR__ . DIRECTORY_SEPARATOR . '*-test.php');
if ($testFiles === false || $testFiles === []) {
    fwrite(STDERR, "No se encontraron archivos de prueba.\n");
    exit(1);
}
sort($testFiles, SORT_STRING);

putenv('BODEGA_DB_DRIVER=sqlite');
putenv('BODEGA_DB_DSN=sqlite::memory:');
putenv('BODEGA_DB_PATH=:memory:');

foreach ($testFiles as $testFile) {
    $process = proc_open([PHP_BINARY, $testFile], [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, dirname(__DIR__));
    if (!is_resource($process)) {
        fwrite(STDERR, 'No se pudo iniciar la prueba ' . basename($testFile) . ".\n");
        exit(1);
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($process);

    if ($stdout !== '') {
        fwrite(STDOUT, $stdout);
    }
    if ($stderr !== '') {
        fwrite(STDERR, $stderr);
    }
    if ($exitCode !== 0) {
        fwrite(STDERR, 'La prueba ' . basename($testFile) . " falló (código {$exitCode}).\n");
        exit($exitCode > 0 ? $exitCode : 1);
    }
}