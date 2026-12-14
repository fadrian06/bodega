<?php
declare(strict_types=1);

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
    <title>Bodega — Gestión inteligente</title>
    <link rel="icon" type="image/svg+xml" href="resources/img/favicon.svg?v=<?= filemtime(__DIR__ . '/resources/img/favicon.svg') ?>">
    <link rel="stylesheet" href="resources/css/app.css?v=<?= filemtime(__DIR__ . '/resources/css/app.css') ?>">
    <script src="resources/js/app.js?v=<?= filemtime(__DIR__ . '/resources/js/app.js') ?>" defer></script>
</head>
<body>
    <div id="app" aria-live="polite"></div>
</body>
</html>