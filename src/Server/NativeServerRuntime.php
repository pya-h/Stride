<?php

declare(strict_types=1);

namespace Stride\Server;

use Closure;
use RuntimeException;
use Stride\Http\Request;
use Stride\Http\Response;
use Throwable;

/**
 * Wraps the native stride extension loop (`Stride\Rt\Server::run`) with
 * optional pcntl_fork multi-worker supervision and post-fork WorkerLifecycle.
 */
final class NativeServerRuntime implements ServerRuntime
{
    private const SIGNAL_POLL_INTERVAL_US = 10_000;

    public function name(): string
    {
        return 'native';
    }

    public function isAvailable(): bool
    {
        return extension_loaded('stride') && class_exists('Stride\\Rt\\Server', false);
    }

    public function serve(callable $handler, ServerOptions $options, ?WorkerLifecycle $lifecycle = null): never
    {
        if (!$this->isAvailable()) {
            throw new RuntimeException(
                'Worker mode needs the native stride extension; build it under ext/ and load it with '
                . '-d extension=..., or use FPM / php -S instead (see ext/README.md).',
            );
        }
        $supervised = $options->workers > 1 || $options->maxRequests > 0 || $options->maxRssBytes > 0;
        if ($supervised && (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid') || !function_exists('pcntl_signal'))) {
            throw new RuntimeException('Worker mode with more than one worker or recycling needs ext-pcntl.');
        }

        $nativeHandler = self::adaptHandler($handler);
        $nativeOptions = $options->toNativeOptions();

        if (!$supervised) {
            self::runWorker($nativeHandler, $options, $nativeOptions, 0, $lifecycle, null);
            exit(0);
        }

        // one listener owned by the supervisor: recycled workers inherit the
        // same socket, so connections queued in its backlog are never dropped
        $listenerFd = \Stride\Rt\Server::bind($options->host, $options->port);

        /** @var array<int, int> $children pid => workerId */
        $children = [];
        for ($workerId = 0; $workerId < $options->workers; $workerId++) {
            $pid = self::forkWorker($nativeHandler, $options, $nativeOptions, $workerId, $lifecycle, $listenerFd);
            if ($pid === -1) {
                foreach (array_keys($children) as $child) {
                    posix_kill($child, SIGTERM);
                }
                throw new RuntimeException('pcntl_fork failed; worker mode cannot start.');
            }
            $children[$pid] = $workerId;
        }

        $shutdown = false;
        $failed = false;
        pcntl_async_signals(true);
        $forward = static function (int $signal) use (&$children, &$shutdown): void {
            $shutdown = true;
            foreach (array_keys($children) as $child) {
                posix_kill($child, $signal);
            }
        };
        pcntl_signal(SIGTERM, $forward);
        pcntl_signal(SIGINT, $forward);

        while ($children !== []) {
            $status = 0;
            // WNOHANG poll: a blocking waitpid never dispatches the PHP signal
            // handler (the syscall is restarted), so SIGTERM would be lost
            $pid = pcntl_waitpid(-1, $status, WNOHANG);
            if ($pid <= 0) {
                usleep(self::SIGNAL_POLL_INTERVAL_US);
                continue;
            }
            $exitedWorkerId = $children[$pid] ?? 0;
            unset($children[$pid]);

            $cleanRecycle = !$shutdown
                && ($options->maxRequests > 0 || $options->maxRssBytes > 0)
                && pcntl_wifexited($status)
                && pcntl_wexitstatus($status) === 0;
            if ($cleanRecycle) {
                $replacementPid = self::forkWorker($nativeHandler, $options, $nativeOptions, $exitedWorkerId, $lifecycle, $listenerFd);
                if ($replacementPid > 0) {
                    $children[$replacementPid] = $exitedWorkerId;
                    continue;
                }
                fwrite(STDERR, "stride worker respawn failed for slot {$exitedWorkerId}\n");
            }

            if (!$shutdown) {
                // a worker died unexpectedly: stop the rest so an orchestrator
                // restarts the whole service instead of a shrinking pool
                $failed = true;
                $shutdown = true;
                foreach (array_keys($children) as $child) {
                    posix_kill($child, SIGTERM);
                }
            }
        }

        exit($failed ? 1 : 0);
    }

    /**
     * @param Closure(array<string, mixed>): array<int|string, mixed> $nativeHandler
     * @param array<string, int> $nativeOptions
     */
    private static function forkWorker(
        Closure $nativeHandler,
        ServerOptions $options,
        array $nativeOptions,
        int $workerId,
        ?WorkerLifecycle $lifecycle,
        int $listenerFd,
    ): int {
        $pid = pcntl_fork();
        if ($pid === 0) {
            try {
                self::runWorker($nativeHandler, $options, $nativeOptions, $workerId, $lifecycle, $listenerFd);
            } catch (Throwable $error) {
                fwrite(STDERR, 'stride worker failed: ' . $error->getMessage() . "\n");
                exit(1);
            }
            exit(0);
        }

        return $pid;
    }

    /**
     * @param Closure(array<string, mixed>): array<int|string, mixed> $nativeHandler
     * @param array<string, int> $nativeOptions
     */
    private static function runWorker(
        Closure $nativeHandler,
        ServerOptions $options,
        array $nativeOptions,
        int $workerId,
        ?WorkerLifecycle $lifecycle,
        ?int $listenerFd,
    ): void {
        $lifecycle?->onWorkerStart($workerId);
        try {
            if ($listenerFd === null) {
                \Stride\Rt\Server::run($nativeHandler, $options->host, $options->port, $nativeOptions);
            } else {
                \Stride\Rt\Server::runWithFd($listenerFd, $nativeHandler, $nativeOptions);
            }
        } finally {
            $lifecycle?->onWorkerStop($workerId);
        }
    }

    /**
     * @param callable(Request): Response $handler
     * @return Closure(array<string, mixed>): array<int|string, mixed>
     */
    public static function adaptHandler(callable $handler): Closure
    {
        return static function (array $request) use ($handler): array {
            try {
                $query = [];
                $queryString = (string) ($request['query_string'] ?? '');
                if ($queryString !== '') {
                    parse_str($queryString, $query);
                }

                $headers = [];
                $rawHeaders = $request['headers'] ?? [];
                if (is_array($rawHeaders)) {
                    foreach ($rawHeaders as $name => $value) {
                        if (is_string($name) && is_scalar($value)) {
                            $headers[$name] = (string) $value;
                        }
                    }
                }

                $internal = new Request(
                    method: (string) ($request['method'] ?? 'GET'),
                    path: (string) ($request['path'] ?? '/'),
                    query: $query,
                    headers: $headers,
                    body: (string) ($request['body'] ?? ''),
                    remoteIp: (string) ($request['remote_addr'] ?? ''),
                    headersNormalized: true,
                );
                $response = $handler($internal);

                $pairs = [];
                foreach ($response->headers as $name => $value) {
                    $pairs[] = [(string) $name, $value];
                }

                $stream = $response->stream;
                if ($stream !== null) {
                    $iterator = null;
                    $started = false;
                    $next = static function () use (&$iterator, &$started, $stream): string|false|null {
                        try {
                            if ($iterator === null) {
                                $iterator = (static function () use ($stream): \Generator {
                                    foreach ($stream as $chunk) {
                                        if (is_string($chunk)) {
                                            yield $chunk;
                                        } elseif ($chunk instanceof \Stringable) {
                                            yield (string) $chunk;
                                        } else {
                                            throw new \RuntimeException('Response stream chunks must be strings.');
                                        }
                                    }
                                })();
                                $started = false;
                            }
                            if ($started) {
                                $iterator->next();
                            } else {
                                $started = true;
                            }
                            if (!$iterator->valid()) {
                                $iterator = null;

                                return null;
                            }

                            return $iterator->current();
                        } catch (Throwable $error) {
                            error_log('stride worker stream failed: ' . $error->getMessage());
                            $iterator = null;

                            return false;
                        }
                    };

                    return [$response->status, $pairs, '', $next];
                }

                return [$response->status, $pairs, $response->body];
            } catch (Throwable $error) {
                error_log('stride worker request failed: ' . $error->getMessage());

                return [500, [['content-type', 'text/plain; charset=utf-8']], "500 Internal Server Error\n"];
            }
        };
    }
}
