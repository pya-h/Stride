<?php

declare(strict_types=1);

use function Stride\Tests\assertSame;
use function Stride\Tests\repositoryRoot;
use function Stride\Tests\test;

test('fiber HTTP server handles buffered and incrementally streamed responses', function (): void {
    if (!class_exists(\Amp\Http\Server\SocketHttpServer::class)
        || !class_exists(\Amp\Future::class)
        || !function_exists('Amp\\async')
        || !function_exists('pcntl_signal')
        || !defined('SIGTERM')) {
        return;
    }

    $ampSource = (new ReflectionClass(\Amp\Future::class))->getFileName();
    if (!is_string($ampSource)) {
        \Stride\Tests\fail('cannot locate the Amp Composer installation');
    }
    $autoload = dirname($ampSource, 4) . '/autoload.php';
    if (!is_file($autoload)) {
        \Stride\Tests\fail('cannot locate the Amp Composer autoloader');
    }

    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($socket === false) {
        \Stride\Tests\fail('cannot allocate a Fiber server port: ' . $error);
    }
    $name = stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int) substr((string) $name, strrpos((string) $name, ':') + 1);

    $root = var_export(repositoryRoot(), true);
    $composerAutoload = var_export($autoload, true);
    $serverCode = <<<PHP
require {$root} . '/src/autoload.php';
require {$composerAutoload};
\$options = new \\Stride\\Server\\ServerOptions(host: '127.0.0.1', port: (int) \$argv[1], maxCoroutines: 32);
\$handler = static function (\\Stride\\Http\\Request \$request): \\Stride\\Http\\Response {
    if (\$request->path === '/stream') {
        return \\Stride\\Http\\Response::stream(['fiber-', 'stream']);
    }

    return \\Stride\\Http\\Response::text(\$request->method . ' ' . \$request->path);
};
(new \\Stride\\AsyncFiber\\FiberServerRuntime())->serve(\$handler, \$options);
PHP;
    $logPath = tempnam(sys_get_temp_dir(), 'stride-fiber-server-');
    if ($logPath === false) {
        \Stride\Tests\fail('cannot create a Fiber server log file');
    }
    $environment = getenv();
    $process = proc_open(
        [PHP_BINARY, '-r', $serverCode, (string) $port],
        [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $logPath, 'a'],
            2 => ['file', $logPath, 'a'],
        ],
        $pipes,
        repositoryRoot(),
        is_array($environment) ? $environment : [],
    );
    if (!is_resource($process)) {
        \Stride\Tests\fail('cannot start the Fiber HTTP server');
    }

    try {
        $ready = false;
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $probe = @fsockopen('127.0.0.1', $port, $probeError, $probeMessage, 0.1);
            if (is_resource($probe)) {
                fclose($probe);
                $ready = true;
                break;
            }
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            usleep(50_000);
        }
        $log = file_get_contents($logPath);
        $status = proc_get_status($process);
        assertSame(
            true,
            $ready,
            'Fiber HTTP server did not start (process=' . json_encode($status) . '): ' . ($log === false ? '' : trim($log)),
        );

        foreach (['/health' => 'GET /health', '/stream' => 'fiber-stream'] as $path => $expected) {
            $context = stream_context_create([
                'http' => [
                    'ignore_errors' => true,
                    'timeout' => 5,
                ],
            ]);
            $body = @file_get_contents('http://127.0.0.1:' . $port . $path, false, $context);
            $headers = $http_response_header;
            $status = 0;
            foreach ($headers as $header) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $match) === 1) {
                    $status = (int) $match[1];
                }
            }
            assertSame(200, $status, 'unexpected response for ' . $path);
            assertSame($expected, $body);
        }
    } finally {
        proc_terminate($process, SIGTERM);
        proc_close($process);
        unlink($logPath);
    }
});
