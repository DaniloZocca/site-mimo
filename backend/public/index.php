<?php

use App\Http\Request;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
// M-81: App\Http\Request não decodifica o JSON de um corpo acima do limite da API (LimitApiRequestBody).
(require_once __DIR__.'/../bootstrap/app.php')
    ->handleRequest(Request::capture());
