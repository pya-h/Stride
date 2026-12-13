<?php

declare(strict_types=1);

namespace Stride\Http;

use InvalidArgumentException;

final class Urls
{
    /**
     * @param array<string, array{path: string, params: array<string, array{optional: bool, default?: mixed}>}> $names
     */
    public function __construct(private readonly array $names) {}

    /** @param array<string, scalar|\BackedEnum|null> $params */
    public function to(string $name, array $params = []): string
    {
        if (!isset($this->names[$name])) {
            throw new InvalidArgumentException('Unknown route name: ' . $name);
        }

        $route = $this->names[$name];
        $used = [];
        $path = preg_replace_callback('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', function (array $match) use ($name, $params, $route, &$used): string {
            $param = $match[1];
            $used[$param] = true;
            if (array_key_exists($param, $params) && $params[$param] !== null) {
                $value = $params[$param];
                $text = $value instanceof \BackedEnum
                    ? (string) $value->value
                    : (is_bool($value) ? ($value ? '1' : '0') : (string) $value);

                return rawurlencode($text);
            }

            $spec = $route['params'][$param] ?? null;
            if ($spec !== null && $spec['optional']) {
                return '';
            }

            throw new InvalidArgumentException("Missing parameter '{$param}' for route '{$name}'.");
        }, $route['path']) ?? throw new InvalidArgumentException('Cannot build the URL path.');

        $path = preg_replace('#/+#', '/', $path)
            ?? throw new InvalidArgumentException('Cannot normalize the generated URL path.');
        if ($path === '') {
            $path = '/';
        }
        if (strlen($path) > 1) {
            $path = rtrim($path, '/');
        }

        foreach ($params as $key => $value) {
            if (!isset($used[$key])) {
                throw new InvalidArgumentException("Unknown parameter '{$key}' for route '{$name}'.");
            }
        }

        return $path;
    }
}
