<?php
declare(strict_types=1);

$publicPath = realpath(__DIR__ . DIRECTORY_SEPARATOR . 'public');
$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$uri = is_string($uri) ? $uri : '/';
$filePath = $publicPath === false
    ? false
    : realpath($publicPath . str_replace('/', DIRECTORY_SEPARATOR, $uri));

if (
    $uri !== '/'
    && $publicPath !== false
    && $filePath !== false
    && str_starts_with($filePath, $publicPath . DIRECTORY_SEPARATOR)
    && is_file($filePath)
) {
    return false;
}

require $publicPath . DIRECTORY_SEPARATOR . 'index.php';
