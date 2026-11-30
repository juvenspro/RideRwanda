<?php
use Illuminate\Http\Request;
define('LARAVEL_START', microtime(true));

if (!is_file(__DIR__.'/../vendor/autoload.php')) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Ride Rwanda setup is incomplete. Run composer install in the project folder and follow README.md.');
}

require __DIR__.'/../vendor/autoload.php';
(require __DIR__.'/../bootstrap/app.php')->handleRequest(Request::capture());
