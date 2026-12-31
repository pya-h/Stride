<?php

declare(strict_types=1);

namespace Stride\Server;

use Stride\Http\Request;
use Stride\Http\Response;

/**
 * Long-running HTTP server runtime contract implemented by the native Rust
 * worker, Swoole/OpenSwoole coroutine server and optional Fiber server.
 */
interface ServerRuntime
{
    public function name(): string;

    public function isAvailable(): bool;

    /**
     * @param callable(Request): Response $handler
     */
    public function serve(callable $handler, ServerOptions $options, ?WorkerLifecycle $lifecycle = null): never;
}
