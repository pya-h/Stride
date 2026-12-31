<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/autoload.php';

use Stride\Async\ProcessThreadPool;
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

$jobs = 16;
$rounds = 25_000;
$payloads = [];
for ($i = 0; $i < $jobs; $i++) {
    $payloads[$i] = ['seed' => 'stride-bench-' . $i, 'rounds' => $rounds];
}

$autoload = sys_get_temp_dir() . '/stride_bench_threads_' . bin2hex(random_bytes(4)) . '.php';
file_put_contents(
    $autoload,
    "<?php\nrequire_once " . var_export(dirname(__DIR__) . '/src/autoload.php', true)
    . ";\nrequire_once " . var_export(__FILE__, true) . ";\n",
);

try {
    $task = new BenchHashTask();
    $syncStart = hrtime(true);
    $expected = [];
    foreach ($payloads as $key => $payload) {
        $expected[$key] = $task($payload);
    }
    $syncMs = (hrtime(true) - $syncStart) / 1_000_000;

    echo "# Stride CPU parallel benchmark — " . date('Y-m-d') . "\n\n";
    echo "Measured on PHP " . PHP_VERSION . " (" . (PHP_ZTS === 1 ? 'ZTS' : 'NTS') . "), {$jobs} tasks x {$rounds} sha256 rounds.\n\n";
    echo "| Engine | Workers | Wall time | Speedup |\n";
    echo "|---|---:|---:|---:|\n";
    printf("| Sync (inline) | 1 | %.1f ms | 1.00x |\n", $syncMs);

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
            printf("| ProcessThreadPool | %d | %.1f ms | %.2fx |\n", $workers, $elapsedMs, $syncMs / $elapsedMs);
        } finally {
            $pool->shutdown();
        }
    }
} finally {
    @unlink($autoload);
}
