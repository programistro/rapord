<?php

declare(strict_types=1);

namespace Rapord\Http;

final class Router
{
    /** @var list<array{method: string, pattern: string, regex: string, params: list<string>, handler: callable}> */
    private array $routes = [];

    public function get(string $pattern, callable $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    private function add(string $method, string $pattern, callable $handler): void
    {
        $params = [];
        $regex = preg_replace_callback(
            '/\{([a-z_]+)\}/',
            static function (array $match) use (&$params): string {
                $params[] = $match[1];

                return '([^/]+)';
            },
            $pattern,
        ) ?? $pattern;
        $this->routes[] = [
            'method' => $method,
            'pattern' => $pattern,
            'regex' => '#^' . $regex . '$#',
            'params' => $params,
            'handler' => $handler,
        ];
    }

    public function dispatch(Request $request): Response
    {
        $pathMatched = false;
        foreach ($this->routes as $route) {
            if (!preg_match($route['regex'], $request->path, $matches)) {
                continue;
            }
            $pathMatched = true;
            if ($route['method'] !== $request->method) {
                continue;
            }
            array_shift($matches);
            $arguments = array_combine($route['params'], $matches) ?: [];

            /** @var Response $response */
            $response = ($route['handler'])($request, ...array_values($arguments));

            return $response;
        }

        return new Response($pathMatched ? 'Method Not Allowed' : 'Not Found', $pathMatched ? 405 : 404, 'text/plain; charset=UTF-8');
    }
}
