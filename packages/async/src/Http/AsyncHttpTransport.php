<?php

declare(strict_types=1);

namespace Stride\Async\Http;

use Closure;
use InvalidArgumentException;

/**
 * Provides the exact $transport closure accepted by generated Stride HTTP clients.
 * Under Swoole/OpenSwoole with SWOOLE_HOOK_ALL enabled, PHP stream HTTP calls yield
 * the coroutine automatically with zero changes to generated client code.
 */
final class AsyncHttpTransport
{
    private const DEFAULT_TIMEOUT_SECONDS = 30.0;

    private function __construct() {}

    /**
     * @return Closure(string, string, array<string, string>, mixed): array{status: int, headers: array<string, string>, body: mixed}
     */
    public static function create(float $timeoutSeconds = self::DEFAULT_TIMEOUT_SECONDS, bool $keepAlive = true): Closure
    {
        if ($timeoutSeconds <= 0.0) {
            throw new InvalidArgumentException('HTTP transport timeout must be positive.');
        }

        return static function (string $method, string $uri, array $headers, mixed $body) use ($timeoutSeconds, $keepAlive): array {
            $streamHeaders = [];
            $hasConnection = false;
            foreach ($headers as $name => $value) {
                if (preg_match('/[\r\n]/', $name . $value) === 1) {
                    throw new InvalidArgumentException('Invalid HTTP header: line breaks are not allowed.');
                }
                if (strcasecmp($name, 'Connection') === 0) {
                    $hasConnection = true;
                }
                $streamHeaders[] = $name . ': ' . $value;
            }
            if ($keepAlive && !$hasConnection) {
                $streamHeaders[] = 'Connection: keep-alive';
            }

            $content = match (true) {
                $body === null => '',
                is_string($body) => $body,
                default => json_encode($body, JSON_THROW_ON_ERROR),
            };

            $context = stream_context_create([
                'http' => [
                    'method' => strtoupper($method),
                    'header' => implode("\r\n", $streamHeaders),
                    'content' => $content,
                    'ignore_errors' => true,
                    'timeout' => $timeoutSeconds,
                    'protocol_version' => 1.1,
                ],
            ]);

            $raw = @file_get_contents($uri, false, $context);
            $rawHeaders = function_exists('http_get_last_response_headers')
                ? (http_get_last_response_headers() ?? [])
                : ($http_response_header ?? []);
            [$status, $responseHeaders] = self::parseResponseHeaders($rawHeaders);
            $decoded = json_decode((string) $raw, true);

            return [
                'status' => $status,
                'headers' => $responseHeaders,
                'body' => json_last_error() === JSON_ERROR_NONE ? $decoded : (string) $raw,
            ];
        };
    }

    /**
     * @param list<string> $lines
     * @return array{0: int, 1: array<string, string>}
     */
    public static function parseResponseHeaders(array $lines): array
    {
        $status = 0;
        $headers = [];

        foreach ($lines as $line) {
            if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $line, $match) === 1) {
                $status = (int) $match[1];
                // reset headers on redirects so only the final hop headers remain
                $headers = [];
                continue;
            }

            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }

            $name = strtolower(trim(substr($line, 0, $colon)));
            $value = trim(substr($line, $colon + 1));
            if ($name !== '') {
                $headers[$name] = $value;
            }
        }

        return [$status, $headers];
    }
}
