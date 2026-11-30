<?php

declare(strict_types=1);

namespace App;

final class Router
{
    /**
     * @var list<array{method: string, pattern: string, regex: string, handler: callable}>
     */
    private array $routes = [];

    /**
     * @param callable(Request, array<string, string>): Response $handler
     */
    public function add(string $method, string $pattern, callable $handler): void
    {
        $normalized = Request::normalizePath($pattern);
        $regex = preg_replace('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', '(?P<$1>[^/]+)', $normalized);
        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $normalized,
            'regex' => '#^' . $regex . '$#',
            'handler' => $handler,
        ];
    }

    public function dispatch(Request $request): Response
    {
        $method = $request->method();
        $lookupMethod = $method === 'HEAD' ? 'GET' : $method;
        $path = $request->path();

        $allowedMethods = [];

        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path, $matches) !== 1) {
                continue;
            }

            if ($route['method'] === $method || ($method === 'HEAD' && $route['method'] === $lookupMethod)) {
                $params = [];
                foreach ($matches as $key => $value) {
                    if (is_string($key)) {
                        $params[$key] = $value;
                    }
                }

                try {
                    return ($route['handler'])($request, $params);
                } catch (HttpException $e) {
                    return Response::error($e->errorCode(), $e->getMessage(), $e->status());
                }
            }

            $allowedMethods[] = $route['method'];
            if ($route['method'] === 'GET') {
                $allowedMethods[] = 'HEAD';
            }
        }

        if ($allowedMethods !== []) {
            $unique = array_values(array_unique($allowedMethods));
            sort($unique);
            return Response::error(
                'method_not_allowed',
                I18n::t('error.method_not_allowed'),
                405
            )->withHeader('Allow', implode(', ', $unique));
        }

        return Response::error('not_found', I18n::t('error.not_found'), 404);
    }
}
