<?php

declare(strict_types=1);

use Stride\Async\ProcessThreadPool;
use Stride\Async\Threads\ParallelThreadPool;
use Stride\Async\Threads\SwooleTaskPool;
use Stride\Compiler\Compiler;

use function Stride\Tests\assertFalse;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\assertTrue;
use function Stride\Tests\test;

#[\Stride\Attributes\ParallelTask]
final class TestSquareTask
{
    public function __invoke(mixed $payload): mixed
    {
        if (!is_int($payload)) {
            throw new InvalidArgumentException('expected int payload');
        }

        return $payload * $payload;
    }
}

#[\Stride\Attributes\ParallelTask]
final class TestCrashTask
{
    public function __invoke(mixed $payload): mixed
    {
        if ($payload === 'die') {
            exit(99);
        }

        return 'alive:' . (string) $payload;
    }
}

#[\Stride\Attributes\ParallelTask]
final class TestSleepTask
{
    public function __invoke(mixed $payload): mixed
    {
        usleep((int) $payload);

        return getmypid();
    }
}

#[\Stride\Attributes\ParallelTask]
final class TestBarrierTask
{
    public function __invoke(mixed $payload): mixed
    {
        if (!is_string($payload)) {
            throw new InvalidArgumentException('expected barrier directory');
        }

        $marker = $payload . '/' . getmypid();
        if (file_put_contents($marker, 'ready', LOCK_EX) === false) {
            throw new RuntimeException('failed to write worker barrier marker');
        }

        $deadline = hrtime(true) + 5_000_000_000;
        do {
            $markers = glob($payload . '/*');
            if (is_array($markers) && count($markers) >= 2) {
                return getmypid();
            }
            usleep(1_000);
        } while (hrtime(true) < $deadline);

        throw new RuntimeException('sibling worker did not reach the barrier');
    }
}

test('threads: ProcessThreadPool runs tasks in parallel, preserves keys, propagates errors and recovers crashes', function (): void {
    if (!function_exists('pcntl_fork') || !function_exists('stream_socket_pair')) {
        return;
    }

    $autoload = sys_get_temp_dir() . '/stride_thread_autoload_' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($autoload, "<?php\nrequire_once " . var_export(dirname(__DIR__, 3) . '/src/autoload.php', true) . ";\nrequire_once " . var_export(__FILE__, true) . ";\n");

    $pool = new ProcessThreadPool(workers: 2, autoloadFile: $autoload);
    try {
        $caps = $pool->capabilities();
        assertSame('process', $caps['engine']);
        assertFalse($caps['true_threads']);
        assertSame(2, $caps['max_workers']);

        assertSame([], $pool->map(TestSquareTask::class, []));
        assertSame(49, $pool->submit(TestSquareTask::class, 7));
        assertSame(
            ['a' => 4, 'b' => 9, 'c' => 16, 'd' => 25],
            $pool->map(TestSquareTask::class, ['a' => 2, 'b' => 3, 'c' => 4, 'd' => 5]),
        );

        $barrier = sys_get_temp_dir() . '/stride_thread_barrier_' . bin2hex(random_bytes(4));
        mkdir($barrier, 0700);
        try {
            $pids = $pool->map(TestBarrierTask::class, [$barrier, $barrier]);
        } finally {
            foreach (glob($barrier . '/*') ?: [] as $marker) {
                @unlink($marker);
            }
            @rmdir($barrier);
        }
        assertTrue($pids[0] !== $pids[1], 'tasks should execute in separate worker processes');

        // exception propagation
        $err = assertThrows(InvalidArgumentException::class, static fn () => $pool->submit(TestSquareTask::class, 'bad'));
        assertTrue(str_contains($err->getMessage(), 'expected int payload'));

        // crash recovery: exiting worker is restarted and subsequent work succeeds
        assertThrows(RuntimeException::class, static fn () => $pool->submit(TestCrashTask::class, 'die'));
        assertSame('alive:ok', $pool->submit(TestCrashTask::class, 'ok'));
    } finally {
        $pool->shutdown();
        @unlink($autoload);
    }
});

test('threads: ParallelThreadPool reports honest ZTS requirement on NTS PHP', function (): void {
    if (!ParallelThreadPool::isAvailable()) {
        $error = assertThrows(RuntimeException::class, static fn () => new ParallelThreadPool(2));
        assertTrue(str_contains($error->getMessage(), 'ZTS'));
        return;
    }

    $pool = new ParallelThreadPool(2);
    assertTrue($pool->capabilities()['true_threads']);
    $pool->shutdown();
});

test('threads: SwooleTaskPool dispatches task messages cleanly via stub server', function (): void {
    $stubServer = new class () {
        /**
         * @param list<array<string, mixed>> $tasks
         * @return list<array<string, mixed>>
         */
        public function taskCo(array $tasks, float $timeout): array
        {
            return array_map(static fn (array $task): array => SwooleTaskPool::dispatch($task), $tasks);
        }
    };

    $pool = new SwooleTaskPool($stubServer, workers: 2);
    assertSame('swoole-task', $pool->capabilities()['engine']);
    assertSame(['x' => 9, 'y' => 16], $pool->map(TestSquareTask::class, ['x' => 3, 'y' => 4]));
    assertThrows(RuntimeException::class, static fn () => $pool->submit(TestSquareTask::class, 'nope'));
    $pool->shutdown();
});

test('threads: Compiler validates #[ParallelTask] classes and rejects non-transferable types', function (): void {
    $root = sys_get_temp_dir() . '/stride_parallel_compiler_' . bin2hex(random_bytes(4));
    mkdir($root . '/app', 0777, true);
    mkdir($root . '/config', 0777, true);

    try {
        file_put_contents($root . '/config/app.php', "<?php return ['namespace' => 'ParallelFixture\\\\', 'paths' => ['app'], 'app_module' => 'ParallelFixture\\\\AppModule'];\n");
        file_put_contents($root . '/app/AppModule.php', "<?php\nnamespace ParallelFixture;\n#[\\Stride\\Attributes\\Module]\nfinal class AppModule {}\n");
        file_put_contents($root . '/app/GoodTask.php', "<?php\nnamespace ParallelFixture;\n#[\\Stride\\Attributes\\ParallelTask]\nfinal class GoodTask {\n    public function __invoke(int \$n): int { return \$n * 2; }\n}\n");
        file_put_contents($root . '/app/BadTask.php', "<?php\nnamespace ParallelFixture;\n#[\\Stride\\Attributes\\ParallelTask]\nfinal class BadTask {\n    public function __construct(\\PDO \$db) {}\n    public function __invoke(\\Closure \$fn): object { return \$fn; }\n}\n");

        $config = require $root . '/config/app.php';
        $result = (new Compiler($root, $config))->compile();
        $messages = array_map(static fn ($d): string => $d->message, $result->diagnostics->all());
        $joined = implode("\n", $messages);

        assertTrue(str_contains($joined, 'BadTask') && str_contains($joined, 'required constructor parameter'));
        assertTrue(str_contains($joined, 'parameter $fn is not safely transferable'));
        assertTrue(str_contains($joined, 'return type is not safely transferable'));
        assertFalse(str_contains($joined, 'GoodTask'));
    } finally {
        foreach (glob($root . '/app/*') ?: [] as $file) {
            @unlink($file);
        }
        @unlink($root . '/config/app.php');
        @rmdir($root . '/app');
        @rmdir($root . '/config');
        @rmdir($root);
    }
});

test('threads: ProcessThreadPool isolates sibling workers on crash and Compiler rejects invalid task constructors/DTOs', function (): void {
    if (function_exists('pcntl_fork') && function_exists('stream_socket_pair')) {
        $autoload = sys_get_temp_dir() . '/stride_thread_autoload4_' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($autoload, "<?php\nrequire_once " . var_export(dirname(__DIR__, 3) . '/src/autoload.php', true) . ";\nrequire_once " . var_export(__FILE__, true) . ";\n");
        $pool = new ProcessThreadPool(workers: 4, autoloadFile: $autoload);
        try {
            $first = $pool->map(TestSleepTask::class, [10_000, 10_000, 10_000, 10_000]);
            assertSame(4, count($first));
            assertThrows(RuntimeException::class, static fn () => $pool->map(TestCrashTask::class, ['a', 'die', 'b', 'c']));
            assertSame(['x' => 'alive:x', 'y' => 'alive:y', 'z' => 'alive:z', 'w' => 'alive:w'], $pool->map(TestCrashTask::class, ['x' => 'x', 'y' => 'y', 'z' => 'z', 'w' => 'w']));
        } finally {
            $pool->shutdown();
            @unlink($autoload);
        }
    }

    $root = sys_get_temp_dir() . '/stride_parallel_strict_' . bin2hex(random_bytes(4));
    mkdir($root . '/app', 0777, true);
    mkdir($root . '/config', 0777, true);

    try {
        file_put_contents($root . '/config/app.php', "<?php return ['namespace' => 'ParallelStrict\\\\', 'paths' => ['app'], 'app_module' => 'ParallelStrict\\\\AppModule'];\n");
        file_put_contents($root . '/app/AppModule.php', "<?php\nnamespace ParallelStrict;\n#[\\Stride\\Attributes\\Module]\nfinal class AppModule {}\n");
        file_put_contents($root . '/app/LeakyDto.php', "<?php\nnamespace ParallelStrict;\nfinal readonly class LeakyDto {\n    public function __construct(public \\PDO \$db) {}\n}\n");
        file_put_contents($root . '/app/DtoTask.php', "<?php\nnamespace ParallelStrict;\n#[\\Stride\\Attributes\\ParallelTask]\nfinal class DtoTask {\n    public function __invoke(LeakyDto \$in): int { return 1; }\n}\n");
        file_put_contents($root . '/app/RequiredScalarTask.php', "<?php\nnamespace ParallelStrict;\n#[\\Stride\\Attributes\\ParallelTask]\nfinal class RequiredScalarTask {\n    public function __construct(int \$seed) {}\n    public function __invoke(int \$n): int { return \$n; }\n}\n");
        file_put_contents($root . '/app/PrivateCtorTask.php', "<?php\nnamespace ParallelStrict;\n#[\\Stride\\Attributes\\ParallelTask]\nfinal class PrivateCtorTask {\n    private function __construct() {}\n    public function __invoke(int \$n): int { return \$n; }\n}\n");
        file_put_contents($root . '/app/OptionalDepTask.php', "<?php\nnamespace ParallelStrict;\n#[\\Stride\\Attributes\\ParallelTask]\nfinal class OptionalDepTask {\n    public function __construct(?\\PDO \$db = null) {}\n    public function __invoke(int \$n): int { return \$n; }\n}\n");

        $config = require $root . '/config/app.php';
        $result = (new Compiler($root, $config))->compile();
        $joined = implode("\n", array_map(static fn ($d): string => $d->message, $result->diagnostics->all()));

        assertTrue(str_contains($joined, 'DtoTask') && str_contains($joined, 'not safely transferable'));
        assertTrue(str_contains($joined, 'RequiredScalarTask') && str_contains($joined, 'required constructor parameter'));
        assertTrue(str_contains($joined, 'PrivateCtorTask') && str_contains($joined, 'constructor must be public'));
        assertTrue(str_contains($joined, 'OptionalDepTask') && str_contains($joined, 'non-transferable optional constructor parameter'));
    } finally {
        foreach (glob($root . '/app/*') ?: [] as $file) {
            @unlink($file);
        }
        @unlink($root . '/config/app.php');
        @rmdir($root . '/app');
        @rmdir($root . '/config');
        @rmdir($root);
    }
});
