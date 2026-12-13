<?php

declare(strict_types=1);

namespace Stride\Kernel;

use Stride\Http\HttpException;

final class Router
{
    /** Match the compiler's internal tree keys. */
    private const PARAM_KEY = "\0@";
    private const ROUTE_KEY = "\0route";

    /**
     * @param array<string, array<string, int>> $static
     * @param array<string, array<string, mixed>> $tree
     * @param array<int, array{method: string, path: string, params: array<string, array<string, mixed>>, name: ?string}> $routes
     */
    public function __construct(
        private readonly array $static,
        private readonly array $tree,
        private readonly array $routes,
    ) {}

    /**
     * @return array{route: int, params: array<string, string|null>}
     */
    public function match(string $method, string $path): array
    {
        $result = $this->matchMethod($method, $path);
        if ($result === null && $method === 'HEAD') {
            $result = $this->matchMethod('GET', $path);
        }

        if ($result !== null) {
            return $result;
        }

        $allow = $this->allow($path);
        if ($allow !== []) {
            throw new HttpException(405, 'Method not allowed.', 'method_not_allowed', ['allow' => implode(', ', $allow)]);
        }

        throw new HttpException(404, 'Not found.', 'not_found');
    }

    /** @return list<string> */
    public function allow(string $path): array
    {
        $allowed = [];
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            if ($this->matchMethod($method, $path) !== null) {
                $allowed[] = $method;
                if ($method === 'GET') {
                    $allowed[] = 'HEAD';
                }
            }
        }

        sort($allowed);

        return $allowed;
    }

    /**
     * @return array{route: int, params: array<string, string|null>}|null
     */
    private function matchMethod(string $method, string $path): ?array
    {
        if (isset($this->static[$method][$path])) {
            return ['route' => $this->static[$method][$path], 'params' => []];
        }

        $node = $this->tree[$method] ?? null;
        if ($node === null) {
            return null;
        }

        $segments = $path === '/' ? [] : explode('/', substr($path, 1));
        $raw = [];
        foreach ($segments as $segment) {
            if ($segment === '') {
                return null;
            }
            if ($segment !== self::PARAM_KEY && isset($node[$segment]) && is_array($node[$segment])) {
                $node = $node[$segment];
                continue;
            }
            if (isset($node[self::PARAM_KEY]) && is_array($node[self::PARAM_KEY])) {
                $node = $node[self::PARAM_KEY];
                $raw[] = $segment;
                continue;
            }

            return null;
        }

        if (!isset($node[self::ROUTE_KEY])) {
            return null;
        }

        $routeId = (int) $node[self::ROUTE_KEY];
        $specs = $this->routes[$routeId]['params'] ?? [];
        $params = [];
        $index = 0;

        foreach ($specs as $name => $spec) {
            if ($index < count($raw)) {
                $value = $raw[$index];
                if (!$this->matchesType($value, $spec)) {
                    return null;
                }
                $params[$name] = rawurldecode($value);
                $index++;
                continue;
            }

            if (($spec['optional'] ?? false) === true) {
                $params[$name] = $spec['hasDefault'] ?? false ? ($spec['default'] ?? null) : null;
                continue;
            }

            return null;
        }

        if ($index !== count($raw)) {
            return null;
        }

        return ['route' => $routeId, 'params' => $params];
    }

    /** @param array<string, mixed> $spec */
    private function matchesType(string $value, array $spec): bool
    {
        if ($value === '') {
            return false;
        }

        $valid = match ($spec['type'] ?? 'string') {
            'int' => preg_match('/^-?\d+$/', $value) === 1,
            'uuid' => preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $value) === 1,
            'slug' => preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $value) === 1,
            'alpha' => preg_match('/^[a-zA-Z]+$/', $value) === 1,
            'alnum' => preg_match('/^[a-zA-Z0-9]+$/', $value) === 1,
            default => true,
        };
        if (!$valid) {
            return false;
        }

        if (($spec['type'] ?? 'string') === 'int') {
            $number = (int) $value;
            if (isset($spec['min']) && $number < $spec['min']) {
                return false;
            }
            if (isset($spec['max']) && $number > $spec['max']) {
                return false;
            }
        }

        return true;
    }
}
