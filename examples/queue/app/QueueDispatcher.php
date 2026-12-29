<?php

declare(strict_types=1);

namespace Example\Queue;

use Stride\Attributes\Provider;
use Stride\Config\Config;
use Stride\Queue\JobCatalog;
use Stride\Queue\Queue;
use Stride\Queue\QueueDriver;

#[Provider]
final class QueueDispatcher
{
    private readonly Queue $queue;

    public function __construct(QueueDriver $driver, Config $config)
    {
        $metadata = $config->get('queue.metadata');
        if (!is_string($metadata) || $metadata === '') {
            throw new \RuntimeException('queue.metadata must point to the compiled jobs.php file.');
        }
        $this->queue = new Queue($driver, JobCatalog::fromFile($metadata));
    }

    public function dispatch(SendWelcomeEmail $job): string
    {
        return $this->queue->dispatch($job);
    }
}
