<?php

declare(strict_types=1);

namespace Stride\Kernel;

use Stride\Http\HttpException;
use Stride\Validation\Ints;

final class Router
{
    /** Match the compiler's internal tree keys. */
    private const PARAM_KEY = "\0@";
    private const ROUTE_KEY = "\0route";

    /** @var class-string|string the extension class; only loaded when the extension is */
    private const NATIVE = 'Stride\\Rt\\Router';

    private readonly bool $native;

    /** @var list<string> HTTP methods that have at least one registered route */
    private readonly array $methods;

    /** @var \Stride\Rt\Router|null the per-instance native router; each app loads its own table */
    private mixed $nativeHandler = null;

    /**
     * @param array<string, array<string, int>> $static
     * @param array<string, array<string, mixed>> $tree
     * @param array<int, array{method: string, path: string, params: array<string, array<string, mixed>>, name: ?string}> $routes
     */
    public function __construct(
        private readonly array $static,
        private readonly array $tree,
        private readonly array $routes,
        string $engine = 'auto',
    ) {
        $methods = [];
        foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            if (isset($this->static[$method]) || isset($this->tree[$method])) {
                $methods[] = $method;
            }
        }
        $this->methods = $methods;

        $this->native = $engine !== 'php'
            && extension_loaded(\Stride\Engine\NativeEngine::EXTENSION)
            && class_exists(self::NATIVE);

        if ($this->native) {
            $native = self::NATIVE;
            $this->nativeHandler = new $native();
            $this->nativeHandler->load($this->nativeRoutes());
        }
    }

    /** Which matcher this app instance actually uses: 'php' or 'native'. */
    public function engine(): string
    {
        return $this->native ? 'native' : 'php';
    }

    /**
     * @return array{route: int, params: array<string, string|null>}
     */
    public function match(string $method, string $path): array
    {
        $handler = $this->nativeHandler;
        if ($handler !== null) {
            $found = $handler->match($method, $path);
            if ($found !== null) {
                return $found;
            }

            $allow = $this->allow($path);
            if ($allow !== []) {
                throw new HttpException(405, 'Method not allowed.', 'method_not_allowed', ['allow' => implode(', ', $allow)]);
            }

            throw new HttpException(404, 'Not found.', 'not_found');
        }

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
        $handler = $this->nativeHandler;
        if ($handler !== null) {
            return $handler->allowed($path);
        }

        $allowed = [];
        foreach ($this->methods as $method) {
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

    private function nativeRoutes(): string
    {
        $document = ['schema' => 2, 'routes' => []];
        foreach ($this->routes as $id => $route) {
            $document['routes'][] = [
                'id' => $id,
                'method' => $route['method'],
                'path' => $route['path'],
                'params' => (object) $route['params'],
                'name' => $route['name'],
            ];
        }

        return json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array{route: int, params: array<string, string|null>}|null
     */
    private function matchMethod(string $method, string $path): ?array
    {
        if ($path === '' || $path[0] !== '/') {
            return null;
        }

        if (isset($this->static[$method][$path])) {
            return ['route' => $this->static[$method][$path], 'params' => []];
        }

        $node = $this->tree[$method] ?? null;
        if ($node === null) {
            return null;
        }

        $segments = $path === '/' ? [] : explode('/', substr($path, 1));
        $count = count($segments);
        $index = 0;
        $raw = [];
        // a static segment is tried first but may dead-end; remember the param branch to retry it
        $alternatives = [];

        while (true) {
            if ($index === $count && isset($node[self::ROUTE_KEY])) {
                $match = $this->bindParams((int) $node[self::ROUTE_KEY], $raw);
                if ($match !== null) {
                    return $match;
                }
            }

            if ($index < $count) {
                $segment = $segments[$index];
                // NUL never appears in a real URL; internal tree keys are NUL-prefixed
                if ($segment !== '' && !str_contains($segment, "\0")) {
                    $static = $node[$segment] ?? null;
                    $param = $node[self::PARAM_KEY] ?? null;
                    if (is_array($static)) {
                        if (is_array($param)) {
                            $alternatives[] = [$param, $index + 1, array_merge($raw, [$segment])];
                        }
                        $node = $static;
                        $index++;
                        continue;
                    }
                    if (is_array($param)) {
                        $node = $param;
                        $raw[] = $segment;
                        $index++;
                        continue;
                    }
                }
            }

            if ($alternatives === []) {
                return null;
            }
            [$node, $index, $raw] = array_pop($alternatives);
        }
    }

    /**
     * @param list<string> $raw
     * @return array{route: int, params: array<string, string|null>}|null
     */
    private function bindParams(int $routeId, array $raw): ?array
    {
        $specs = $this->routes[$routeId]['params'] ?? [];
        $params = [];
        $index = 0;
        $captured = count($raw);

        foreach ($specs as $name => $spec) {
            if ($index < $captured) {
                $value = $raw[$index];
                if (!$this->matchesType($value, $spec)) {
                    return null;
                }
                $params[$name] = rawurldecode($value);
                $index++;
                continue;
            }

            if (($spec['optional'] ?? false) === true) {
                $params[$name] = ($spec['hasDefault'] ?? false) ? ($spec['default'] ?? null) : null;
                continue;
            }

            return null;
        }

        if ($index !== $captured) {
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

        $type = $spec['type'] ?? 'string';
        if ($type === 'int') {
            $number = Ints::parse($value);
            if ($number === null) {
                return false;
            }
            if (isset($spec['min']) && $number < $spec['min']) {
                return false;
            }
            if (isset($spec['max']) && $number > $spec['max']) {
                return false;
            }

            return true;
        }

        return match ($type) {
            'uuid' => preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\z/', $value) === 1,
            'slug' => preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*\z/', $value) === 1,
            'alpha' => preg_match('/^[a-zA-Z]+\z/', $value) === 1,
            'alnum' => preg_match('/^[a-zA-Z0-9]+\z/', $value) === 1,
            default => true,
        };
    }
}
