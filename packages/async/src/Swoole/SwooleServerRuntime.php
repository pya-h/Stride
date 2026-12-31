<?php

declare(strict_types=1);

namespace Stride\Async\Swoole;

use RuntimeException;
use Stride\Async\Async;
use Stride\Async\Context;
use Stride\Http\Request;
use Stride\Http\Response;
use Stride\Server\ServerOptions;
use Stride\Server\ServerRuntime;
use Stride\Server\WorkerLifecycle;
use Throwable;

/**
 * Swoole/OpenSwoole coroutine HTTP server runtime with incremental streaming/SSE
 * support, post-fork WorkerLifecycle hooks and graceful SIGTERM drain.
 */
final class SwooleServerRuntime implements ServerRuntime
{
    private const GRACEFUL_SHUTDOWN_SECONDS = 30;
    private const PACKAGE_OVERHEAD_BYTES = 65_536;

    public function name(): string
    {
        return 'swoole';
    }

    public function isAvailable(): bool
    {
        return SwooleCompat::isLoaded();
    }

    public function serve(callable $handler, ServerOptions $options, ?WorkerLifecycle $lifecycle = null): never
    {
        if (!$this->isAvailable()) {
            throw new RuntimeException(
                'Server runtime "swoole" requires stride/async with ext-swoole or ext-openswoole loaded.',
            );
        }

        SwooleCompat::enableHooks();

        $serverClass = SwooleCompat::httpServerClass();
        $server = new $serverClass($options->host, $options->port);

        $settings = [
            'worker_num' => $options->workers,
            'enable_coroutine' => true,
            'hook_flags' => SwooleCompat::hookAllFlag(),
            'max_coroutine' => $options->maxCoroutines,
            'open_tcp_nodelay' => true,
            'reload_async' => true,
            'max_wait_time' => self::GRACEFUL_SHUTDOWN_SECONDS,
        ];
        if ($options->taskWorkers > 0) {
            $settings['task_worker_num'] = $options->taskWorkers;
            $settings['task_enable_coroutine'] = true;
        }
        if ($options->maxRequests > 0) {
            $settings['max_request'] = $options->maxRequests;
        }
        if ($options->maxBodyBytes > 0) {
            // reserve room for headers and framing so Stride's handler emits the 413 response
            $settings['package_max_length'] = $options->maxBodyBytes + $options->maxHeaderBytes + self::PACKAGE_OVERHEAD_BYTES;
        }
        $server->set($settings);

        if ($options->taskWorkers > 0) {
            $server->on('task', static function (object $srv, object $task): void {
                $data = is_array($task->data ?? null) ? $task->data : [];
                $task->finish(\Stride\Async\Threads\SwooleTaskPool::dispatch($data));
            });
            $server->on('finish', static function (): void {});
        }

        $server->on('workerStart', static function (object $srv, int $workerId) use ($lifecycle): void {
            Async::setRuntime(new SwooleRuntime(enableHooks: false));
            // task workers do not serve HTTP traffic; avoid allocating HTTP pools there
            if (!($srv->taskworker ?? false)) {
                $lifecycle?->onWorkerStart($workerId);
            }
        });

        $server->on('workerStop', static function (object $srv, int $workerId) use ($lifecycle): void {
            try {
                if (!($srv->taskworker ?? false)) {
                    $lifecycle?->onWorkerStop($workerId);
                }
            } finally {
                Async::reset();
            }
        });

        $server->on('request', static function (object $rawRequest, object $rawResponse) use ($handler): void {
            try {
                $request = self::convertRequest($rawRequest);
                $response = $handler($request);
                self::emitResponse($rawResponse, $request->method, $response);
            } catch (Throwable $error) {
                error_log('stride swoole request failed: ' . $error->getMessage());
                $rawResponse->status(500);
                $rawResponse->header('content-type', 'text/plain; charset=utf-8');
                $rawResponse->end("500 Internal Server Error\n");
            } finally {
                Context::clear();
            }
        });

        $server->start();
        exit(0);
    }

    /**
     * Converts a Swoole/OpenSwoole request object (or compatible stub) to a
     * Stride Request without requiring the extension in unit tests.
     */
    public static function convertRequest(object $rawRequest): Request
    {
        $server = is_array($rawRequest->server ?? null) ? $rawRequest->server : [];
        $rawHeaders = is_array($rawRequest->header ?? null) ? $rawRequest->header : [];
        $headers = [];
        foreach ($rawHeaders as $name => $value) {
            if (is_string($name) && is_scalar($value)) {
                $headers[strtolower($name)] = (string) $value;
            }
        }

        $query = [];
        if (is_array($rawRequest->get ?? null)) {
            $query = $rawRequest->get;
        } elseif (isset($server['query_string']) && is_string($server['query_string']) && $server['query_string'] !== '') {
            parse_str($server['query_string'], $query);
        }

        $body = '';
        if (method_exists($rawRequest, 'rawContent')) {
            $content = $rawRequest->rawContent();
            $body = is_string($content) ? $content : '';
        }

        $uri = (string) ($server['request_uri'] ?? '/');
        $path = $uri === '' ? '/' : $uri;
        $qpos = strpos($path, '?');
        if ($qpos !== false) {
            $path = substr($path, 0, $qpos);
        }

        return new Request(
            method: strtoupper((string) ($server['request_method'] ?? 'GET')),
            path: $path,
            query: $query,
            headers: $headers,
            body: $body,
            remoteIp: (string) ($server['remote_addr'] ?? ''),
            headersNormalized: true,
        );
    }

    /**
     * Emits a Stride Response onto a Swoole/OpenSwoole response object (or stub),
     * streaming `$response->stream` chunks incrementally via `$rawResponse->write()`.
     */
    public static function emitResponse(object $rawResponse, string $requestMethod, Response $response): void
    {
        $rawResponse->status($response->status);
        foreach ($response->headers as $name => $value) {
            $rawResponse->header((string) $name, $value);
        }

        $bodyless = ($response->status >= 100 && $response->status < 200)
            || in_array($response->status, [204, 205, 304], true);
        if ($bodyless || $requestMethod === 'HEAD') {
            $rawResponse->end('');

            return;
        }

        if ($response->stream !== null) {
            foreach ($response->stream as $chunk) {
                $data = is_string($chunk) ? $chunk : ($chunk instanceof \Stringable ? (string) $chunk : throw new RuntimeException('Response stream chunks must be strings.'));
                if ($data !== '' && $rawResponse->write($data) === false) {
                    // peer closed the stream mid-flight
                    break;
                }
            }
            $rawResponse->end('');

            return;
        }

        $rawResponse->end($response->body);
    }
}
