<?php
declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

$app = QslMail\Application::fromGlobals();
$app->handleGlobals()->emit();
