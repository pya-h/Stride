<?php

declare(strict_types=1);

namespace Stride\Queue;

use Closure;
use InvalidArgumentException;
use LogicException;
use Throwable;

final class QueueWorker
{
    /** @var Closure(string): object */
    private Closure $resolveService;

    /**
     * @param callable(string): object $resolveService
     */
    public function __construct(
        private readonly QueueDriver $driver,
        private readonly JobCatalog $catalog,
        callable $resolveService,
    ) {
        $this->resolveService = Closure::fromCallable($resolveService);
    }

    public function runOnce(string $queue, string $worker, int $leaseSeconds = 60): ?QueueWorkResult
    {
        if ($queue === '' || $worker === '' || $leaseSeconds < 1) {
            throw new InvalidArgumentException('Queue name and worker must be non-empty, and lease must be positive.');
        }

        $message = $this->driver->reserve($queue, $worker, $leaseSeconds);
        if ($message === null) {
            return null;
        }

        $definition = $this->catalog->definition($message->job);
        if ($definition === null) {
            $error = 'Job is not registered in the compiled queue catalog: ' . $message->job;

            return $this->complete($message->id, 'failed', $error, function () use ($message, $worker, $error): void {
                $this->driver->fail($message->id, $worker, time(), $error);
            });
        }

        try {
            $job = $this->catalog->decode($message->job, $message->payload);
            $dependencies = [];
            foreach ($definition['handler'] as $serviceType) {
                $service = ($this->resolveService)($serviceType);
                if (!is_object($service) || !is_a($service, $serviceType)) {
                    throw new LogicException('Resolved job handler dependency has the wrong type: ' . $serviceType);
                }
                $dependencies[] = $service;
            }
            $job->handle(...$dependencies);
        } catch (Throwable $error) {
            $messageText = self::errorMessage($error);
            if ($message->attempts >= $definition['tries']) {
                return $this->complete($message->id, 'failed', $messageText, function () use ($message, $worker, $messageText): void {
                    $this->driver->fail($message->id, $worker, time(), $messageText);
                });
            }

            $delayIndex = max(0, min($message->attempts - 1, count($definition['backoff']) - 1));
            $delay = $definition['backoff'][$delayIndex] ?? 0;
            $now = time();
            $availableAt = $delay > PHP_INT_MAX - $now ? PHP_INT_MAX : $now + $delay;

            return $this->complete(
                $message->id,
                'released',
                $messageText,
                function () use ($message, $worker, $availableAt, $messageText): void {
                    $this->driver->release($message->id, $worker, $availableAt, $messageText);
                },
            );
        }

        return $this->complete($message->id, 'processed', null, function () use ($message, $worker): void {
            $this->driver->acknowledge($message->id, $worker);
        });
    }

    /** @param callable(): void $operation */
    private function complete(string $id, string $outcome, ?string $error, callable $operation): QueueWorkResult
    {
        try {
            $operation();
        } catch (QueueLeaseException $lease) {
            return new QueueWorkResult($id, 'stale', self::errorMessage($lease));
        }

        return new QueueWorkResult($id, $outcome, $error);
    }

    private static function errorMessage(Throwable $error): string
    {
        return substr($error::class . ': ' . $error->getMessage(), 0, 4096);
    }
}
