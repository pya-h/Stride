<?php

declare(strict_types=1);

namespace Example\Threads;

use Stride\Async\ProcessThreadPool;
use Stride\Async\ThreadPool;
use Stride\Attributes\Provider;
use Stride\Config\Config;

/**
 * Binds ThreadPool to the zero-third-party NTS ProcessThreadPool so the
 * example runs in parallel across OS cores without requiring ZTS PHP.
 */
#[Provider]
final class ConfiguredThreadPool implements ThreadPool
{
    private readonly ProcessThreadPool $pool;

    public function __construct(Config $config)
    {
        $workers = $config->int('threads.workers', 2);
        $autoload = $config->get('threads.autoload');
        $this->pool = new ProcessThreadPool(
            workers: max(1, $workers),
            autoloadFile: is_string($autoload) && $autoload !== '' ? $autoload : null,
        );
    }

    public function submit(string $taskClass, mixed $payload = null): mixed
    {
        return $this->pool->submit($taskClass, $payload);
    }

    public function map(string $taskClass, iterable $payloads): array
    {
        return $this->pool->map($taskClass, $payloads);
    }

    public function shutdown(): void
    {
        $this->pool->shutdown();
    }

    public function capabilities(): array
    {
        return $this->pool->capabilities();
    }
}
