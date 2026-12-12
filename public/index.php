<?php

use App\Http\Requests\Mail\MailWebhookBodyLimit;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Request as BaseRequest;
use Symfony\Component\HttpFoundation\Response;

define('LARAVEL_START', microtime(true));

// Determine if the application is in maintenance mode...
if (file_exists($maintenance = __DIR__.'/../storage/framework/maintenance.php')) {
    require $maintenance;
}

// Register the Composer autoloader...
require __DIR__.'/../vendor/autoload.php';

// Bootstrap Laravel and handle the request...
/** @var Application $app */
$app = require_once __DIR__.'/../bootstrap/app.php';

// Request::capture() decodes JSON before even the first global middleware.
Request::enableHttpMethodParameterOverride();
$request = BaseRequest::createFromGlobals();
if (MailWebhookBodyLimit::exceeded($request)) {
    (new Response('', 413))->send();

    return;
}

$app->handleRequest(Request::createFromBase($request));
