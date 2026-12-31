<?php

declare(strict_types=1);

namespace Stride\Queue\Cli;

use InvalidArgumentException;
use Stride\Application;
use Stride\Cli\CommandProvider;
use Stride\Config\Config;
use Stride\Db\PdoDatabase;
use Stride\Queue\Drivers\DatabaseQueueDriver;
use Stride\Queue\JobCatalog;
use Stride\Queue\QueueDriver;
use Stride\Queue\QueueWorker;
use Throwable;

final class QueueCommandProvider implements CommandProvider
{
    public function commands(): array
    {
        return [
            ['name' => 'queue:install', 'description' => 'Create the database queue tables and reservation index'],
            ['name' => 'queue:work', 'description' => 'Run compiled jobs from the configured queue driver'],
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $options
     */
    public function handle(string $command, string $root, array $config, array $options): int
    {
        try {
            return match ($command) {
                'queue:install' => $this->install($config),
                'queue:work' => $this->work($root, $config, $options),
                default => 2,
            };
        } catch (Throwable $error) {
            fwrite(STDERR, 'error: ' . $error->getMessage() . "\n");

            return 1;
        }
    }

    /** @param array<string, mixed> $config */
    private function install(array $config): int
    {
        $queueConfig = array_key_exists('queue', $config) ? $config['queue'] : [];
        if (!is_array($queueConfig)) {
            throw new InvalidArgumentException('Queue configuration must be an array.');
        }
        $queueOptions = $queueConfig;
        $config['queue'] = $queueOptions;
        $driverConfig = new Config($config);
        $driver = new DatabaseQueueDriver(new PdoDatabase($driverConfig), $driverConfig);
        $driver->install();
        $table = $queueOptions['table'] ?? 'stride_queue_jobs';
        echo 'installed: ' . (is_string($table) ? $table : 'stride_queue_jobs') . "\n";

        return 0;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $options
     */
    private function work(string $root, array $config, array $options): int
    {
        $appModule = $config['app_module'] ?? null;
        if (!is_string($appModule) || $appModule === '') {
            fwrite(STDERR, "error: app_module is required for queue:work\n");

            return 1;
        }

        $metadataFile = rtrim($root, '/') . '/var/cache/stride/jobs.php';
        $catalog = JobCatalog::fromFile($metadataFile);
        $application = Application::create($appModule, $root);
        $driver = $application->resolveService(QueueDriver::class);
        if (!$driver instanceof QueueDriver) {
            fwrite(STDERR, "error: configured QueueDriver binding is invalid\n");

            return 1;
        }

        $worker = new QueueWorker($driver, $catalog, $application->resolveService(...));
        $queue = $options['queue'] ?? 'default';
        $sleep = $options['sleep'] ?? 1;
        $maxJobs = $options['max_jobs'] ?? null;
        $lease = $options['lease'] ?? 60;
        $concurrency = $options['concurrency'] ?? 1;
        $once = ($options['once'] ?? false) === true;
        if (!is_string($queue) || $queue === '' || !is_int($sleep) || $sleep < 1
            || ($maxJobs !== null && (!is_int($maxJobs) || $maxJobs < 1))
            || !is_int($lease) || $lease < 1
            || !is_int($concurrency) || $concurrency < 1) {
            fwrite(STDERR, "error: invalid queue worker options\n");

            return 2;
        }

        $workerId = 'worker-' . (getmypid() ?: 0) . '-' . bin2hex(random_bytes(8));
        $running = true;
        self::installSignalHandlers($running);
        $processed = 0;

        $isAsync = class_exists(\Stride\Async\Async::class, false) && \Stride\Async\Async::isAsync();
        if ($concurrency > 1 && !$isAsync) {
            fwrite(STDERR, "warning: --concurrency={$concurrency} requires an active async runtime; running sequentially\n");
            $concurrency = 1;
        }

        if ($concurrency > 1) {
            $processed = self::runConcurrent($worker, $queue, $workerId, $lease, $sleep, $maxJobs, $once, $concurrency, $running);
        } else {
            while ($running) {
                $result = $worker->runOnce($queue, $workerId, $lease);
                if ($result === null) {
                    if ($once) {
                        break;
                    }
                    sleep($sleep);

                    continue;
                }
                $processed++;
                if ($result->outcome !== 'processed') {
                    fwrite(STDERR, $result->outcome . ' job ' . $result->id . ': ' . $result->error . "\n");
                }
                if ($once || ($maxJobs !== null && $processed >= $maxJobs)) {
                    break;
                }
            }
        }
        echo 'processed: ' . $processed . "\n";

        return 0;
    }

    private static function runConcurrent(
        QueueWorker $worker,
        string $queue,
        string $workerId,
        int $lease,
        int $sleep,
        ?int $maxJobs,
        bool $once,
        int $concurrency,
        bool &$running,
    ): int {
        $processed = 0;
        $inFlight = 0;
        $slots = [];
        for ($slot = 0; $slot < $concurrency; $slot++) {
            $slots[] = static function () use ($worker, $queue, $workerId, $slot, $lease, $sleep, $maxJobs, $once, &$running, &$processed, &$inFlight): void {
                $slotId = $workerId . '-c' . $slot;
                try {
                    while ($running) {
                        if ($maxJobs !== null && ($processed + $inFlight) >= $maxJobs) {
                            break;
                        }
                        $inFlight++;
                        try {
                            $result = $worker->runOnce($queue, $slotId, $lease);
                        } finally {
                            $inFlight--;
                        }
                        if ($result === null) {
                            if ($once) {
                                break;
                            }
                            \Stride\Async\Async::sleep((float) $sleep);
                            continue;
                        }
                        $processed++;
                        if ($result->outcome !== 'processed') {
                            fwrite(STDERR, $result->outcome . ' job ' . $result->id . ': ' . $result->error . "\n");
                        }
                        if ($once || ($maxJobs !== null && $processed >= $maxJobs)) {
                            break;
                        }
                    }
                } finally {
                    \Stride\Async\Context::clear();
                }
            };
        }

        \Stride\Async\Async::all($slots);

        return $processed;
    }

    private static function installSignalHandlers(bool &$running): void
    {
        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal')) {
            return;
        }
        pcntl_async_signals(true);
        $stop = static function () use (&$running): void {
            $running = false;
        };
        pcntl_signal(SIGINT, $stop);
        pcntl_signal(SIGTERM, $stop);
    }
}
