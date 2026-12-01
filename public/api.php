<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use App\AuthController;
use App\AuthService;
use App\Config;
use App\Db;
use App\ExportController;
use App\HealthController;
use App\I18n;
use App\ListController;
use App\ListRepository;
use App\Logger;
use App\RateLimiter;
use App\Request;
use App\Response;
use App\Router;
use App\ServiceWorkerController;
use App\TaskController;
use App\TaskRepository;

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
    $swController = new ServiceWorkerController();
    $authService = new AuthService($db, $config, RateLimiter::fromConfig($db, $config), $logger);
    $authController = new AuthController($authService);
    $listRepository = new ListRepository($db);
    $taskRepository = new TaskRepository($db);
    $listController = new ListController($authService, $listRepository, $config);
    $taskController = new TaskController($authService, $taskRepository, $config);
    $exportController = new ExportController($authService, $taskRepository);

    $router->add('GET', '/healthz', static fn (Request $req, array $params): Response => $healthController->check());
    $router->add('GET', '/sw.js', static fn (Request $req, array $params): Response => $swController->script());
    $router->add('POST', '/api/login', static fn (Request $req, array $params): Response => $authController->login($req));
    $router->add('POST', '/api/logout', static fn (Request $req, array $params): Response => $authController->logout($req));
    $router->add('POST', '/api/logout-all', static fn (Request $req, array $params): Response => $authController->logoutAll($req));
    $router->add('GET', '/api/me', static fn (Request $req, array $params): Response => $authController->me($req));

    $router->add('GET', '/api/lists', static fn (Request $req, array $params): Response => $listController->index($req));
    $router->add('POST', '/api/lists', static fn (Request $req, array $params): Response => $listController->create($req));
    $router->add('PATCH', '/api/lists/{id}', static fn (Request $req, array $params): Response => $listController->update($req, $params));
    $router->add('DELETE', '/api/lists/{id}', static fn (Request $req, array $params): Response => $listController->delete($req, $params));
    $router->add('POST', '/api/lists/{id}/restore', static fn (Request $req, array $params): Response => $listController->restore($req, $params));

    $router->add('GET', '/api/lists/{id}/tasks', static fn (Request $req, array $params): Response => $taskController->index($req, $params));
    $router->add('POST', '/api/lists/{id}/tasks', static fn (Request $req, array $params): Response => $taskController->create($req, $params));
    $router->add('PATCH', '/api/tasks/{id}', static fn (Request $req, array $params): Response => $taskController->update($req, $params));
    $router->add('DELETE', '/api/tasks/{id}', static fn (Request $req, array $params): Response => $taskController->delete($req, $params));
    $router->add('POST', '/api/tasks/{id}/restore', static fn (Request $req, array $params): Response => $taskController->restore($req, $params));

    $router->add('GET', '/api/export', static fn (Request $req, array $params): Response => $exportController->export($req));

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
