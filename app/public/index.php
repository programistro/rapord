<?php

declare(strict_types=1);

use Rapord\App;
use Rapord\Core\Config;
use Rapord\Http\Request;
use Rapord\Http\Response;

$root = dirname(__DIR__);

// PHP's built-in server routes every request through this script; serve real files
// (CSS/JS) directly instead of returning 404 for them.
if (PHP_SAPI === 'cli-server') {
    $file = __DIR__ . parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if ($file !== __DIR__ . '/' && is_file($file)) {
        return false;
    }
}

if (!is_file($root . '/vendor/autoload.php')) {
    http_response_code(500);
    echo 'composer dependencies are missing: run `composer install` in app/';
    return;
}
require $root . '/vendor/autoload.php';

// Merge the process environment first: on shared hosting (alwaysdata) config is
// set in the admin panel and may not appear in $_SERVER (variables_order=GPCS).
$config = Config::fromEnvironment($root, getenv('RAPORD_ENV') ?: null, array_merge(getenv() ?: [], $_SERVER));
date_default_timezone_set($config->get('APP_TIMEZONE', 'UTC'));

$request = Request::fromGlobals();
try {
    $app = App::boot($config);
    $response = $app->router->dispatch($request);
} catch (Throwable $exception) {
    error_log(sprintf('[%s] %s: %s at %s:%d', $request->path, $exception::class, $exception->getMessage(), $exception->getFile(), $exception->getLine()));
    $response = Response::json(['error' => 'internal error'], 500);
}
$response->send();
