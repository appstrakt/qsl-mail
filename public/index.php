<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$installer = new QslMail\Installer();
if (!$installer->finished()) {
    $installer->handleGlobals()->emit();
    exit;
}

$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (str_contains($requestPath, '/install')) {
    $installer->handleGlobals()->emit();
    exit;
}

$app = QslMail\Application::fromGlobals();
$app->handleGlobals()->emit();
