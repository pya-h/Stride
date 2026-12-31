<?php

declare(strict_types=1);

use Example\Threads\Tasks\HashWorkInput;
use Example\Threads\Tasks\HashWorkResult;
use Example\Threads\Tasks\HashWorkTask;
use Stride\Async\ProcessThreadPool;

$root = __DIR__;
$bootstrap = $root . '/bootstrap.php';
require_once $bootstrap;

$inputs = [];
for ($i = 0; $i < 8; $i++) {
    $inputs[] = new HashWorkInput(label: 'item-' . $i, payload: 'stride-' . $i, rounds: 20_000);
}

$task = new HashWorkTask();
$syncStart = hrtime(true);
$syncResults = array_map($task, $inputs);
$syncMs = (hrtime(true) - $syncStart) / 1_000_000;

$pool = new ProcessThreadPool(workers: 4, autoloadFile: $bootstrap);
try {
    $parStart = hrtime(true);
    /** @var list<HashWorkResult> $parResults */
    $parResults = array_values($pool->map(HashWorkTask::class, $inputs));
    $parMs = (hrtime(true) - $parStart) / 1_000_000;
} finally {
    $pool->shutdown();
}

$pids = [];
foreach ($parResults as $i => $result) {
    if ($result->digest !== $syncResults[$i]->digest) {
        fwrite(STDERR, "digest mismatch for {$result->label}\n");
        exit(1);
    }
    $pids[$result->pid] = true;
}

printf(
    "Sequential (1 process): %.1f ms\nProcessThreadPool (4 workers, %d distinct PIDs): %.1f ms (%.2fx speedup)\n",
    $syncMs,
    count($pids),
    $parMs,
    $parMs > 0.0 ? $syncMs / $parMs : 0.0,
);
