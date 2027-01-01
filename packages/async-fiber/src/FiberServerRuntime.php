<?php

declare(strict_types=1);

namespace Stride\AsyncFiber;

use Amp\ByteStream\BufferException;
use Amp\ByteStream\ReadableIterableStream;
use Amp\Http\Server\DefaultErrorHandler;
use Amp\Http\Server\Driver\DefaultHttpDriverFactory;
use Amp\Http\Server\Request as AmpRequest;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response as AmpResponse;
use Amp\Http\Server\SocketHttpServer;
use Amp\Socket\BindContext;
use Amp\Socket\InternetAddress;
use Closure;
use Psr\Log\NullLogger;
use RuntimeException;
use Stride\Async\Async;
use Stride\Http\Request;
use Stride\Http\Response;
use Stride\Server\ServerOptions;
use Stride\Server\ServerRuntime;
use Stride\Server\WorkerLifecycle;
use Throwable;

final class FiberServerRuntime implements ServerRuntime
{
    public function name(): string
    {
        return 'fiber';
    }

    public function isAvailable(): bool
    {
        return class_exists(\Amp\Future::class)
            && class_exists(SocketHttpServer::class)
            && class_exists(\Revolt\EventLoop::class)
            && function_exists('Amp\\async')
            && function_exists('Amp\\trapSignal');
    }

    public function serve(callable $handler, ServerOptions $options, ?WorkerLifecycle $lifecycle = null): never
    {
        if (!$this->isAvailable()) {
            throw new RuntimeException(
                'Fiber server mode requires stride/async-fiber with amphp/amp, amphp/http-server, and revolt/event-loop.',
            );
        }
        if ($options->workers !== 1 || $options->taskWorkers !== 0) {
            throw new RuntimeException('The Fiber server runtime currently supports one worker and no task workers.');
        }
        if ($options->maxRequests !== 0 || $options->maxRssBytes !== 0) {
            throw new RuntimeException('The Fiber server runtime does not support worker recycling options.');
        }
        if (!function_exists('pcntl_signal') || !defined('SIGINT') || !defined('SIGTERM')) {
            throw new RuntimeException('Fiber server shutdown handling requires ext-pcntl signal constants.');
        }

        $runtime = new FiberRuntime();
        $logger = new NullLogger();
        $server = SocketHttpServer::createForDirectAccess(
            logger: $logger,
            enableCompression: false,
            concurrencyLimit: max(1, $options->maxCoroutines),
            allowedMethods: null,
            httpDriverFactory: new DefaultHttpDriverFactory(
                logger: $logger,
                streamTimeout: max(1, (int) ceil(max($options->readTimeoutMs, $options->writeTimeoutMs) / 1000)),
                connectionTimeout: max(1, (int) ceil($options->readTimeoutMs / 1000)),
                headerSizeLimit: max(1, $options->maxHeaderBytes),
                bodySizeLimit: $options->maxBodyBytes > 0 ? $options->maxBodyBytes : PHP_INT_MAX,
            ),
        );
        $server->expose(
            self::address($options->host, $options->port),
            (new BindContext())->withTcpNoDelay(),
        );

        $requestHandler = new class (Closure::fromCallable($handler), $runtime, $options->maxBodyBytes, $options->maxHeaders) implements RequestHandler {
            public function __construct(
                private readonly Closure $handler,
                private readonly FiberRuntime $runtime,
                private readonly int $maxBodyBytes,
                private readonly int $maxHeaders,
            ) {}

            public function handleRequest(AmpRequest $request): AmpResponse
            {
                return $this->runtime->runInScope(function () use ($request): AmpResponse {
                    $rawHeaders = $request->getHeaders();
                    $headerCount = array_sum(array_map('count', $rawHeaders));
                    if ($headerCount > $this->maxHeaders) {
                        return new AmpResponse(
                            status: 431,
                            headers: ['content-type' => 'text/plain; charset=utf-8'],
                            body: "431 Request Header Fields Too Large\n",
                        );
                    }

                    try {
                        $bodyLimit = $this->maxBodyBytes > 0 ? $this->maxBodyBytes : PHP_INT_MAX;
                        $body = $request->getBody()->buffer(limit: $bodyLimit);
                    } catch (BufferException) {
                        return new AmpResponse(
                            status: 413,
                            headers: ['content-type' => 'text/plain; charset=utf-8'],
                            body: "413 Payload Too Large\n",
                        );
                    }

                    $uri = $request->getUri();
                    $query = [];
                    $queryString = $uri->getQuery();
                    if ($queryString !== '') {
                        parse_str($queryString, $query);
                    }

                    $headers = [];
                    foreach ($rawHeaders as $name => $values) {
                        $headers[strtolower($name)] = implode(
                            strtolower($name) === 'cookie' ? '; ' : ', ',
                            $values,
                        );
                    }

                    $remoteAddress = $request->getClient()->getRemoteAddress();
                    $response = ($this->handler)(new Request(
                        method: $request->getMethod(),
                        path: $uri->getPath() !== '' ? $uri->getPath() : '/',
                        query: $query,
                        headers: $headers,
                        body: $body,
                        remoteIp: $remoteAddress instanceof InternetAddress ? $remoteAddress->getAddress() : '',
                        headersNormalized: true,
                    ));

                    return self::toAmpResponse($request, $response);
                });
            }

            private static function toAmpResponse(AmpRequest $request, Response $response): AmpResponse
            {
                $headers = [];
                foreach ($response->headers as $name => $value) {
                    if ($name === '' || in_array(strtolower($name), ['connection', 'content-length', 'date', 'transfer-encoding'], true)) {
                        continue;
                    }
                    $headers[$name] = $value;
                }
                $statusBodyless = ($response->status >= 100 && $response->status < 200)
                    || in_array($response->status, [204, 205, 304], true);
                if ($statusBodyless) {
                    return new AmpResponse($response->status, $headers);
                }

                if ($request->getMethod() === 'HEAD') {
                    if ($response->stream === null) {
                        $headers['content-length'] = (string) strlen($response->body);
                    }

                    $headResponse = new AmpResponse($response->status, $headers);
                    if ($response->stream !== null) {
                        $headResponse->removeHeader('content-length');
                    }

                    return $headResponse;
                }

                if ($response->stream !== null) {
                    $stream = $response->stream;
                    $chunks = static function () use ($stream): iterable {
                        foreach ($stream as $chunk) {
                            if (is_string($chunk)) {
                                yield $chunk;
                            } elseif ($chunk instanceof \Stringable) {
                                yield (string) $chunk;
                            } else {
                                throw new RuntimeException('Response stream chunks must be strings.');
                            }
                        }
                    };

                    return new AmpResponse(
                        $response->status,
                        $headers,
                        new ReadableIterableStream($chunks()),
                    );
                }

                return new AmpResponse($response->status, $headers, $response->body);
            }
        };

        $errorHandler = new DefaultErrorHandler();
        $lifecycleStarted = false;
        $serverStarted = false;
        Async::setRuntime($runtime);
        try {
            $lifecycle?->onWorkerStart(0);
            $lifecycleStarted = true;
            $server->start($requestHandler, $errorHandler);
            $serverStarted = true;
            \Amp\trapSignal([SIGINT, SIGTERM]);
        } catch (Throwable $error) {
            throw new RuntimeException('Fiber HTTP server failed: ' . $error->getMessage(), 0, $error);
        } finally {
            try {
                if ($serverStarted) {
                    $server->stop();
                }
            } finally {
                try {
                    if ($lifecycleStarted) {
                        $lifecycle?->onWorkerStop(0);
                    }
                } finally {
                    Async::reset();
                }
            }
        }

        exit(0);
    }

    private static function address(string $host, int $port): string
    {
        if (str_contains($host, ':') && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }

        return $host . ':' . $port;
    }
}
