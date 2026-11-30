<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use App\Config;
use App\Db;
use App\HealthController;
use App\I18n;
use App\Logger;
use App\Request;
use App\Response;
use App\Router;

$logger = null;
$hstsEnabled = false;
$requestMethod = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

try {
    $config = Config::load();
    $hstsEnabled = $config->hstsEnabled();
    $logger = Logger::fromConfig($config);
    $db = Db::fromConfig($config, 'web', $logger);

    $request = Request::fromGlobals($config->maxRequestBytes());
    $requestMethod = $request->method();

    $router = new Router();
    $healthController = new HealthController($db);
    $router->add('GET', '/healthz', static fn (Request $req, array $params): Response => $healthController->check());

    $response = $router->dispatch($request);
} catch (\Throwable $e) {
    if ($logger instanceof Logger) {
        $logger->error('Unhandled API exception', [
            'type' => $e::class,
            'message' => $e->getMessage(),
        ]);
    } else {
        error_log('[API] ' . $e::class . ': ' . $e->getMessage());
    }

    $response = Response::error('internal_error', I18n::t('error.internal'), 500);
}

$response->withSecurityHeaders($hstsEnabled)->send($requestMethod === 'HEAD');
