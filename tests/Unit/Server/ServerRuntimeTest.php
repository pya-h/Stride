<?php

declare(strict_types=1);

use Stride\Config\Config;
use Stride\Http\Request;
use Stride\Http\Response;
use Stride\Server\NativeServerRuntime;
use Stride\Server\ServerOptions;
use Stride\Server\ServerRuntimes;
use Stride\Server\WorkerLifecycle;

use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\assertTrue;
use function Stride\Tests\test;

test('server: ServerOptions validates bounds and reads server/legacy worker keys', function (): void {
    $legacy = ServerOptions::fromConfig(new Config([
        'http' => ['max_body_bytes' => 2048],
        'worker' => [
            'max_header_bytes' => 8192,
            'max_headers' => 40,
            'read_timeout_ms' => 5000,
            'write_timeout_ms' => 6000,
        ],
    ]), host: '127.0.0.1', port: 9090, workers: 2);

    assertSame('127.0.0.1', $legacy->host);
    assertSame(9090, $legacy->port);
    assertSame(2, $legacy->workers);
    assertSame(8192, $legacy->maxHeaderBytes);
    assertSame(40, $legacy->maxHeaders);
    assertSame(2048, $legacy->maxBodyBytes);
    assertSame(5000, $legacy->readTimeoutMs);
    assertSame(6000, $legacy->writeTimeoutMs);

    $modern = ServerOptions::fromConfig(new Config([
        'http' => ['max_body_bytes' => 0],
        'server' => [
            'task_workers' => 4,
            'max_coroutines' => 5000,
            'max_requests' => 10_000,
            'max_rss_bytes' => 256 * 1024 * 1024,
            'max_header_bytes' => 4096,
        ],
        'worker' => ['max_header_bytes' => 8192],
    ]));

    assertSame(4, $modern->taskWorkers);
    assertSame(5000, $modern->maxCoroutines);
    assertSame(10_000, $modern->maxRequests);
    assertSame(256 * 1024 * 1024, $modern->maxRssBytes);
    assertSame(4096, $modern->maxHeaderBytes);
    assertSame(PHP_INT_MAX, $modern->toNativeOptions()['max_body_bytes']);
    assertSame(10_000, $modern->toNativeOptions()['max_requests']);
    assertSame(256 * 1024 * 1024, $modern->toNativeOptions()['max_rss_bytes']);

    assertThrows(InvalidArgumentException::class, static fn () => new ServerOptions(port: 70_000));
    assertThrows(InvalidArgumentException::class, static fn () => new ServerOptions(workers: 0));
    assertThrows(InvalidArgumentException::class, static fn () => new ServerOptions(taskWorkers: -1));
    assertThrows(InvalidArgumentException::class, static fn () => new ServerOptions(maxCoroutines: 0));
    assertThrows(InvalidArgumentException::class, static fn () => new ServerOptions(maxRequests: -1));
    assertThrows(InvalidArgumentException::class, static fn () => new ServerOptions(maxRssBytes: -1));

    $missingRoot = sys_get_temp_dir() . '/stride_missing_serve_' . bin2hex(random_bytes(4));
    mkdir($missingRoot, 0777, true);
    try {
        $error = assertThrows(RuntimeException::class, static fn () => \Stride\Application::serveModule('Missing\\AppModule', root: $missingRoot));
        assertTrue(str_contains($error->getMessage(), 'artifact not found'));
    } finally {
        @rmdir($missingRoot);
    }
});

test('server: ServerRuntimes validates names and explains missing runtimes', function (): void {
    assertThrows(InvalidArgumentException::class, static fn () => ServerRuntimes::resolve('invalid'));

    if (!extension_loaded('stride')) {
        $error = assertThrows(RuntimeException::class, static fn () => ServerRuntimes::resolve('native'));
        assertTrue(str_contains($error->getMessage(), 'stride extension'));
    }

    if (!extension_loaded('swoole') && !extension_loaded('openswoole')) {
        $error = assertThrows(RuntimeException::class, static fn () => ServerRuntimes::resolve('swoole'));
        assertTrue(str_contains($error->getMessage(), 'swoole'));
    }

    if (!class_exists(\Stride\AsyncFiber\FiberServerRuntime::class)) {
        $error = assertThrows(RuntimeException::class, static fn () => ServerRuntimes::resolve('fiber'));
        assertTrue(str_contains($error->getMessage(), 'async-fiber'));
    }
});

test('server: NativeServerRuntime::adaptHandler translates request, response and exceptions', function (): void {
    $adapter = NativeServerRuntime::adaptHandler(static function (Request $req): Response {
        if ($req->path === '/boom') {
            throw new RuntimeException('unexpected');
        }

        return Response::json([
            'method' => $req->method,
            'path' => $req->path,
            'q' => $req->query['q'] ?? null,
            'ip' => $req->remoteIp,
        ], 201);
    });

    [$status, $headers, $body] = $adapter([
        'method' => 'POST',
        'path' => '/items',
        'query_string' => 'q=ada',
        'headers' => ['content-type' => 'application/json'],
        'body' => '{}',
        'remote_addr' => '127.0.0.1',
    ]);

    assertSame(201, $status);
    assertSame(['method' => 'POST', 'path' => '/items', 'q' => 'ada', 'ip' => '127.0.0.1'], json_decode($body, true));
    assertTrue($headers !== []);

    [$errStatus, , $errBody] = $adapter(['method' => 'GET', 'path' => '/boom']);
    assertSame(500, $errStatus);
    assertTrue(str_contains($errBody, '500 Internal Server Error'));
});

test('server: WorkerLifecycle contract receives worker id', function (): void {
    $events = [];
    $lifecycle = new class ($events) implements WorkerLifecycle {
        /** @param list<string> $events */
        public function __construct(private array &$events) {}

        public function onWorkerStart(int $workerId): void
        {
            $this->events[] = 'start:' . $workerId;
        }

        public function onWorkerStop(int $workerId): void
        {
            $this->events[] = 'stop:' . $workerId;
        }
    };

    $lifecycle->onWorkerStart(2);
    $lifecycle->onWorkerStop(2);
    assertSame(['start:2', 'stop:2'], $events);
    assertSame('native', (new NativeServerRuntime())->name());
});
