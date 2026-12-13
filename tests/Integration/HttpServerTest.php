<?php

declare(strict_types=1);

namespace Stride\Tests\Integration;

use function Stride\Tests\assertContains;
use function Stride\Tests\assertSame;
use function Stride\Tests\buildSkeleton;
use function Stride\Tests\repositoryRoot;
use function Stride\Tests\test;

/**
 * @param array<string, string> $headers
 * @return array{0: int, 1: string, 2: list<string>}
 */
function httpRequest(string $method, string $url, string $body = '', array $headers = []): array
{
    $lines = [];
    foreach ($headers as $name => $value) {
        $lines[] = $name . ': ' . $value;
    }
    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $lines),
            'content' => $body,
            'ignore_errors' => true,
            'timeout' => 3,
        ],
    ]);
    $responseBody = @file_get_contents($url, false, $context);
    $responseHeaders = $http_response_header;
    $status = 0;
    foreach ($responseHeaders as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $match) === 1) {
            $status = (int) $match[1];
        }
    }

    return [$status, $responseBody === false ? '' : $responseBody, $responseHeaders];
}

test('the compiled skeleton serves real http requests through php -S', function (): void {
    $root = buildSkeleton();

    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($socket === false) {
        \Stride\Tests\fail('cannot allocate a port: ' . $error);
    }
    $name = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int) substr((string) $name, strrpos((string) $name, ':') + 1);

    $environment = getenv();
    $environment['STRIDE_AUTOLOAD'] = repositoryRoot() . '/src/autoload.php';
    $command = [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root . '/public', $root . '/public/index.php'];
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', '/dev/null', 'w'],
        2 => ['file', '/dev/null', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes, $root, $environment);
    if (!is_resource($process)) {
        \Stride\Tests\fail('cannot start php -S');
    }

    try {
        $ready = false;
        for ($attempt = 0; $attempt < 60; $attempt++) {
            $probe = @fsockopen('127.0.0.1', $port, $probeError, $probeMessage, 0.1);
            if (is_resource($probe)) {
                fclose($probe);
                $ready = true;
                break;
            }
            usleep(50_000);
        }
        assertSame(true, $ready, 'php -S did not start');

        $base = 'http://127.0.0.1:' . $port;
        [$status, $body, $headers] = httpRequest('GET', $base . '/health');
        assertSame(200, $status);
        assertSame('{"status":"ok"}', $body);
        assertContains('X-REQUEST-ID:', strtoupper(implode("\n", $headers)));

        [$status, $body] = httpRequest(
            'POST',
            $base . '/users',
            '{"name":"Ada","email":"ada@example.com","age":30}',
            ['Content-Type' => 'application/json'],
        );
        assertSame(201, $status);
        assertContains('"name":"Ada"', $body);

        [$status, $body] = httpRequest('GET', $base . '/users/me', '', ['X-Api-Key' => 'dev-key', 'X-User-Id' => '7']);
        assertSame(200, $status);
        assertSame('{"id":7}', $body);

        [$status] = httpRequest('GET', $base . '/missing');
        assertSame(404, $status);
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});
