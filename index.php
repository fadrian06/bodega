<?php
declare(strict_types=1);

if (PHP_VERSION_ID < 80428) {
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    exit('La Bodeguita requiere PHP 8.4.28 o superior. Versión detectada: ' . htmlspecialchars(PHP_VERSION, ENT_QUOTES, 'UTF-8'));
}

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'self'; img-src 'self' data: https://*.googleusercontent.com; style-src 'self' 'unsafe-inline' https://accounts.google.com; script-src 'self' https://accounts.google.com; connect-src 'self' https://accounts.google.com; frame-src https://accounts.google.com; base-uri 'self'; form-action 'self'; frame-ancestors 'none'");
?><!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <meta name="theme-color" content="#14251f">
    <title>Bodega — Gestión inteligente</title>
    <link rel="manifest" href="manifest.webmanifest">
    <link rel="icon" type="image/svg+xml" href="favicon.svg?v=<?= filemtime(__DIR__ . '/favicon.svg') ?>" sizes="any">
    <link rel="stylesheet" href="assets/css/app.css?v=<?= filemtime(__DIR__ . '/assets/css/app.css') ?>">
    <script src="assets/js/app.js?v=<?= filemtime(__DIR__ . '/assets/js/app.js') ?>" defer></script>
</head>
<body>
    <div id="connection-status" class="connection-status" role="status" hidden>Sin conexión. La interfaz está disponible, pero necesitas internet para consultar o guardar datos.</div>
    <div id="app" aria-live="polite"></div>
</body>
</html>