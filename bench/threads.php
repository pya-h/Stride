<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/autoload.php';

use Stride\Async\ProcessThreadPool;
use Stride\Async\Threads\ParallelThreadPool;
use Stride\Attributes\ParallelTask;

#[ParallelTask]
final class BenchHashTask
{
    /** @param array{seed: string, rounds: int} $payload */
    public function __invoke(mixed $payload): string
    {
        $state = (string) $payload['seed'];
        $rounds = (int) $payload['rounds'];
        for ($i = 0; $i < $rounds; $i++) {
            $state = hash('sha256', $state);
        }

        return $state;
    }
}

/**
 * @param list<string> $command
 * @return array{code:int, stdout:string, stderr:string}
 */
function benchThreadsRunProcess(array $command): array
{
    $stdout = tmpfile();
    $stderr = tmpfile();
    if ($stdout === false || $stderr === false) {
        throw new RuntimeException('cannot create temporary files for subprocess');
    }
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => $stdout, 2 => $stderr], $pipes);
    if (!is_resource($process)) {
        fclose($stdout);
        fclose($stderr);
        throw new RuntimeException('cannot start subprocess: ' . implode(' ', $command));
    }
    fclose($pipes[0]);
    $code = proc_close($process);
    rewind($stdout);
    rewind($stderr);
    $out = (string) stream_get_contents($stdout);
    $err = (string) stream_get_contents($stderr);
    fclose($stdout);
    fclose($stderr);

    return ['code' => $code, 'stdout' => $out, 'stderr' => $err];
}

/**
 * Runs SwooleTaskPool inside a Swoole HTTP server subprocess and returns the
 * timed wall time plus task results.
 *
 * @param array<int|string, array{seed:string, rounds:int}> $payloads
 * @return array{elapsedMs: float, results: array<int|string, mixed>}
 */
function benchThreadsSwooleTaskPool(string $autoloadFile, string $taskClass, array $payloads, int $workers): array
{
    $script = sys_get_temp_dir() . '/stride_swoole_bench_' . getmypid() . '_' . bin2hex(random_bytes(4)) . '.php';
    $resultFile = $script . '.json';
    $autoloadExport = var_export($autoloadFile, true);
    $taskExport = var_export($taskClass, true);
    $payloadExport = var_export($payloads, true);
    $resultExport = var_export($resultFile, true);

    $source = <<<PHP
<?php

declare(strict_types=1);

require {$autoloadExport};

\$workers = {$workers};
\$taskClass = {$taskExport};
\$payloads = {$payloadExport};
\$resultFile = {$resultExport};
\$serverClass = class_exists('Swoole\\\\Http\\\\Server') ? 'Swoole\\\\Http\\\\Server' : 'OpenSwoole\\\\Http\\\\Server';

\$server = new \$serverClass('127.0.0.1', 0);
\$server->set([
    'worker_num' => 1,
    'task_worker_num' => \$workers,
    'task_enable_coroutine' => true,
    'enable_coroutine' => true,
    'log_level' => defined('SWOOLE_LOG_ERROR') ? SWOOLE_LOG_ERROR : 5,
]);
\$server->on('workerStart', static function (\$srv, int \$workerId) use (\$workers, \$taskClass, \$payloads, \$resultFile): void {
    if (\$workerId !== 0) {
        return;
    }
    go(static function () use (\$srv, \$workers, \$taskClass, \$payloads, \$resultFile): void {
        try {
            \$pool = new \Stride\Async\Threads\SwooleTaskPool(\$srv, workers: \$workers);
            \$started = hrtime(true);
            \$results = \$pool->map(\$taskClass, \$payloads);
            \$elapsedMs = (hrtime(true) - \$started) / 1_000_000;
            file_put_contents(\$resultFile, json_encode([
                'ok' => true,
                'elapsedMs' => \$elapsedMs,
                'results' => \$results,
                'capabilities' => \$pool->capabilities(),
            ], JSON_THROW_ON_ERROR));
        } catch (Throwable \$error) {
            file_put_contents(\$resultFile, json_encode([
                'ok' => false,
                'error' => \$error->getMessage(),
            ], JSON_THROW_ON_ERROR));
        }
        \$srv->shutdown();
    });
});
\$server->on('request', static function (\$request, \$response): void {
    \$response->end('ok');
});
\$server->on('task', static function (\$srv, \$task): void {
    \$task->finish(\Stride\Async\Threads\SwooleTaskPool::dispatch(\$task->data));
});
\$server->on('finish', static function (): void {});
\$server->start();
PHP;
    if (file_put_contents($script, $source) === false) {
        throw new RuntimeException("cannot write Swoole helper script {$script}");
    }

    try {
        $process = benchThreadsRunProcess([PHP_BINARY, $script]);
        if (!is_file($resultFile)) {
            throw new RuntimeException(
                "Swoole task pool helper exited with code {$process['code']} without writing a result\n"
                . $process['stdout'] . $process['stderr'],
            );
        }
        $decoded = json_decode((string) file_get_contents($resultFile), true);
        if (!is_array($decoded) || ($decoded['ok'] ?? false) !== true) {
            $error = is_array($decoded) ? (string) ($decoded['error'] ?? 'unknown error') : 'invalid JSON';
            throw new RuntimeException('SwooleTaskPool benchmark failed: ' . $error);
        }

        return [
            'elapsedMs' => (float) $decoded['elapsedMs'],
            'results' => (array) $decoded['results'],
        ];
    } finally {
        @unlink($script);
        @unlink($resultFile);
    }
}

function benchThreadsMain(): void
{
    $jobs = 16;
    $rounds = 25_000;
    $payloads = [];
    for ($i = 0; $i < $jobs; $i++) {
        $payloads[$i] = ['seed' => 'stride-bench-' . $i, 'rounds' => $rounds];
    }

    $autoload = sys_get_temp_dir() . '/stride_bench_threads_' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents(
        $autoload,
        "<?php\n"
        . "define('STRIDE_BENCH_THREADS_LIB', true);\n"
        . 'require_once ' . var_export(dirname(__DIR__) . '/src/autoload.php', true) . ";\n"
        . 'require_once ' . var_export(__FILE__, true) . ";\n",
    );

    try {
        $task = new BenchHashTask();
        $syncStart = hrtime(true);
        $expected = [];
        foreach ($payloads as $key => $payload) {
            $expected[$key] = $task($payload);
        }
        $syncMs = (hrtime(true) - $syncStart) / 1_000_000;

        $nativeJobs = 16;
        $nativeInputBytes = 262_144;
        $nativeInputs = [];
        for ($i = 0; $i < $nativeJobs; $i++) {
            $nativeInputs[] = str_repeat(hash('sha256', 'stride-native-' . $i), (int) ($nativeInputBytes / 64));
        }
        $nativeSyncStart = hrtime(true);
        $nativeExpected = array_map(static fn (string $input): string => hash('sha256', $input), $nativeInputs);
        $nativeSyncMs = (hrtime(true) - $nativeSyncStart) / 1_000_000;

        $lines = [];
        $lines[] = '# Stride CPU parallel benchmark — ' . date('Y-m-d');
        $lines[] = '';
        $lines[] = 'Measured on PHP ' . PHP_VERSION . ' (' . (PHP_ZTS ? 'ZTS' : 'NTS') . '). '
            . "PHP task workload: {$jobs} tasks x {$rounds} sha256 rounds. "
            . "Rust NativePool workload: {$nativeJobs} inputs x {$nativeInputBytes} bytes sha256.";
        $lines[] = '';
        $lines[] = '| Engine | Workload | Workers | Wall time | Speedup |';
        $lines[] = '|---|---|---:|---:|---:|';
        $lines[] = sprintf('| Sync (inline) | php-sha-loop | 1 | %.1f ms | 1.00x |', $syncMs);

        foreach ([2, 4, 8] as $workers) {
            $pool = new ProcessThreadPool(workers: $workers, autoloadFile: $autoload);
            try {
                // warm spawn before timing compute
                $pool->submit(BenchHashTask::class, ['seed' => 'warmup', 'rounds' => 1]);
                $start = hrtime(true);
                $actual = $pool->map(BenchHashTask::class, $payloads);
                $elapsedMs = (hrtime(true) - $start) / 1_000_000;
                if ($actual !== $expected) {
                    throw new RuntimeException("Result mismatch for workers={$workers}");
                }
                $lines[] = sprintf(
                    '| ProcessThreadPool | php-sha-loop | %d | %.1f ms | %.2fx |',
                    $workers,
                    $elapsedMs,
                    $syncMs / $elapsedMs,
                );
            } finally {
                $pool->shutdown();
            }
        }

        if (extension_loaded('swoole') || extension_loaded('openswoole')) {
            foreach ([2, 4, 8] as $workers) {
                $result = benchThreadsSwooleTaskPool($autoload, BenchHashTask::class, $payloads, $workers);
                if ($result['results'] !== $expected) {
                    throw new RuntimeException("SwooleTaskPool result mismatch for workers={$workers}");
                }
                $elapsedMs = $result['elapsedMs'];
                $lines[] = sprintf(
                    '| SwooleTaskPool | php-sha-loop | %d | %.1f ms | %.2fx |',
                    $workers,
                    $elapsedMs,
                    $syncMs / $elapsedMs,
                );
            }
        } else {
            $lines[] = '| SwooleTaskPool | php-sha-loop | - | skipped: ext-swoole/openswoole unavailable | - |';
        }

        if (ParallelThreadPool::isAvailable()) {
            foreach ([2, 4, 8] as $workers) {
                $pool = new ParallelThreadPool(workers: $workers, bootstrap: $autoload);
                try {
                    // warm threads/bootstrap before timing compute
                    $pool->submit(BenchHashTask::class, ['seed' => 'warmup', 'rounds' => 1]);
                    $start = hrtime(true);
                    $actual = $pool->map(BenchHashTask::class, $payloads);
                    $elapsedMs = (hrtime(true) - $start) / 1_000_000;
                    if ($actual !== $expected) {
                        throw new RuntimeException("ParallelThreadPool result mismatch for workers={$workers}");
                    }
                    $lines[] = sprintf(
                        '| ParallelThreadPool | php-sha-loop | %d | %.1f ms | %.2fx |',
                        $workers,
                        $elapsedMs,
                        $syncMs / $elapsedMs,
                    );
                } finally {
                    $pool->shutdown();
                }
            }
        } else {
            $lines[] = '| ParallelThreadPool | php-sha-loop | - | skipped: ZTS PHP + ext-parallel unavailable | - |';
        }

        if (class_exists('Stride\\Rt\\NativePool', false)) {
            $lines[] = sprintf('| PHP hash() sync | rust-sha-batch | 1 | %.1f ms | 1.00x |', $nativeSyncMs);
            foreach ([2, 4, 8] as $workers) {
                $pool = new \Stride\Rt\NativePool($workers);
                try {
                    $pool->hashBatch('sha256', ['warmup']);
                    $start = hrtime(true);
                    $actual = $pool->hashBatch('sha256', $nativeInputs);
                    $elapsedMs = (hrtime(true) - $start) / 1_000_000;
                    if ($actual !== $nativeExpected) {
                        throw new RuntimeException("NativePool result mismatch for workers={$workers}");
                    }
                    $lines[] = sprintf(
                        '| Rust NativePool | rust-sha-batch | %d | %.1f ms | %.2fx |',
                        $workers,
                        $elapsedMs,
                        $nativeSyncMs / $elapsedMs,
                    );
                } finally {
                    $pool->shutdown();
                }
            }
        } else {
            $lines[] = '| Rust NativePool | rust-sha-batch | - | skipped: stride extension unavailable | - |';
        }
        $report = implode("\n", $lines) . "\n";
        echo $report;
        $resultsDir = dirname(__DIR__) . '/bench/results';
        if (!is_dir($resultsDir)) {
            mkdir($resultsDir, 0777, true);
        }
        $resultFile = $resultsDir . '/' . date('Y-m-d') . '-threads-' . (PHP_ZTS ? 'zts' : 'nts') . '.md';
        file_put_contents($resultFile, $report);
        echo "\nwrote {$resultFile}\n";
    } finally {
        @unlink($autoload);
    }
}

if (!defined('STRIDE_BENCH_THREADS_LIB')) {
    benchThreadsMain();
}
