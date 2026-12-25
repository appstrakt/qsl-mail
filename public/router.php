<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$relative = $path;
if (preg_match('#/public(/.*)?$#', $path, $match)) {
    $relative = $match[1] ?? '/';
}
$file = __DIR__ . $relative;
if ($relative !== '/' && is_file($file)) {
    return false;
}
require __DIR__ . '/index.php';
