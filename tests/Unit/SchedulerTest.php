<?php

declare(strict_types=1);

namespace Stride\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use Stride\Application;
use Stride\Config\Config;
use Stride\Db\PdoDatabase;
use Stride\Db\PdoScheduleStore;
use Stride\Scheduler\ScheduleExpression;
use Stride\Scheduler\Scheduler;
use Stride\Scheduler\ScheduleRunContext;
use Stride\Scheduler\ScheduleTask;

use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\assertTrue;
use function Stride\Tests\buildProject;
use function Stride\Tests\diagnosticText;
use function Stride\Tests\project;
use function Stride\Tests\repositoryRoot;
use function Stride\Tests\runCommand;
use function Stride\Tests\test;

final class SchedulerTestProbe
{
    /** @var list<string> */
    public static array $runs = [];

    public function record(string $runId): void
    {
        self::$runs[] = $runId;
    }
}

test('scheduler parses ordered durations and rejects malformed or overflowing values', function (): void {
    assertSame(1_000_000_000, ScheduleExpression::parse('1s')->intervalNanoseconds);
    assertSame(3_720_000_000_000, ScheduleExpression::parse('1h2m')->intervalNanoseconds);
    assertSame(500_000_000, ScheduleExpression::parse('500ms')->intervalNanoseconds);
    assertSame(1_296_000_000_000_000, ScheduleExpression::parse('2w1d')->intervalNanoseconds);

    foreach (['', '0s', '1m1h', '1s1s', '1ms1s', '1.5s', '2x', (string) PHP_INT_MAX . 'w'] as $invalid) {
        assertThrows(\InvalidArgumentException::class, static fn () => ScheduleExpression::parse($invalid));
    }
});

test('scheduler calendar expressions match exact local fields and validate impossible dates', function (): void {
    $timezone = new DateTimeZone('Europe/Paris');
    $atTwo = new DateTimeImmutable('2026-01-03 02:05:00', $timezone);
    $atTwoSecond = new DateTimeImmutable('2026-01-03 02:05:01', $timezone);
    assertTrue(ScheduleExpression::parse('2:*:0')->matches($atTwo));
    assertSame(false, ScheduleExpression::parse('2:*:0')->matches($atTwoSecond));
    assertTrue(ScheduleExpression::parse('15:10:*')->matches(new DateTimeImmutable('2026-01-03 15:10:59', $timezone)));
    assertTrue(ScheduleExpression::parse('*/*/1')->matches(new DateTimeImmutable('2026-02-01 10:11:12', $timezone)));
    assertSame(false, ScheduleExpression::parse('*/*/31')->matches(new DateTimeImmutable('2026-02-28 10:11:12', $timezone)));
    assertTrue(ScheduleExpression::parse('*/*/31')->matches(new DateTimeImmutable('2026-01-31 10:11:12', $timezone)));
    assertTrue(ScheduleExpression::parse('*/*/1 0:*:0')->matches(new DateTimeImmutable('2026-02-01 00:45:00', $timezone)));

    foreach (['24:00:00', '2:60:0', '2026/13/1', '2026/2/29', '*/2/30', '*/1', '2026/1/1 00:00', ' *:*:*'] as $invalid) {
        assertThrows(\InvalidArgumentException::class, static fn () => ScheduleExpression::parse($invalid));
    }
    assertSame('UTC', Scheduler::timezone('UTC')->getName());
    assertThrows(\InvalidArgumentException::class, static fn () => Scheduler::timezone('PST'));
});

test('compiled schedule invokes the existing lazy provider with an optional immutable run context', function (): void {
    [$root, $result] = buildProject('schedule-compiled-provider', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;
use Stride\Tests\Unit\SchedulerTestProbe;

#[Module(providers: [SchedulerTestProbe::class, CleanupService::class])]
final class AppModule {}
PHP,
        'app/CleanupService.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Every;
use Stride\Attributes\Provider;
use Stride\Scheduler\ScheduleRunContext;
use Stride\Tests\Unit\SchedulerTestProbe;

#[Provider(lazy: true)]
final class CleanupService
{
    public function __construct(private SchedulerTestProbe $probe) {}

    #[Every('1s')]
    public function cleanup(ScheduleRunContext $context): void
    {
        $this->probe->record($context->runId);
    }

    #[Every('00:00:00')]
    public function heartbeat(): void
    {
        $this->probe->record('heartbeat');
    }
}
PHP,
    ]);
    assertTrue($result->ok(), diagnosticText($result));

    SchedulerTestProbe::$runs = [];
    $application = Application::create($result->graph->appModule, $root);
    $tasks = $application->scheduledTasks();
    assertSame(2, count($tasks));
    $byMethod = [];
    foreach ($tasks as $task) {
        $byMethod[substr($task->id, strrpos($task->id, '::') + 2)] = $task;
    }
    $cleanup = $byMethod['cleanup'];
    $heartbeat = $byMethod['heartbeat'];

    $context = new ScheduleRunContext(
        $cleanup->id,
        'run-one',
        new DateTimeImmutable('2026-01-01T00:00:00Z'),
        new DateTimeImmutable('2026-01-01T00:00:01Z'),
        'UTC',
    );
    $cleanup->run($context);
    $cleanup->run($context);
    $heartbeat->run($context);
    assertSame(['run-one', 'run-one', 'heartbeat'], SchedulerTestProbe::$runs);
});

test('scheduler rejects unregistered and request-scoped scheduled providers and invalid method contracts', function (): void {
    $root = project('schedule-invalid-providers', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(providers: [RequestJob::class, InvalidJob::class])]
final class AppModule {}
PHP,
        'app/RequestJob.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Every;
use Stride\Attributes\Provider;

#[Provider(scope: 'request')]
final class RequestJob
{
    #[Every('1s')]
    public function run(): void {}
}
PHP,
        'app/InvalidJob.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Every;
use Stride\Attributes\Provider;

#[Provider]
final class InvalidJob
{
    #[Every('1s')]
    public function __construct() {}

    #[Every('1s')]
    private function run(): void {}

    #[Every('1m1h')]
    public function invalid(int $id): void {}

    #[Every('1m1h')]
    public function invalidDuration(): void {}
}
PHP,
        'app/UnregisteredJob.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Every;
use Stride\Attributes\Provider;

#[Provider]
final class UnregisteredJob
{
    #[Every('1s')]
    public function run(): void {}
}
PHP,
    ]);

    $result = \Stride\Tests\compileProject($root);
    assertSame(false, $result->ok());
    $diagnostics = diagnosticText($result);
    assertTrue(str_contains($diagnostics, 'request-scoped providers cannot contain #[Every]'), $diagnostics);
    assertTrue(str_contains($diagnostics, 'cannot target constructors, destructors, or magic methods'), $diagnostics);
    assertTrue(str_contains($diagnostics, '#[Every] methods must be public instance methods'), $diagnostics);
    assertTrue(str_contains($diagnostics, 'duration components must appear once'), $diagnostics);
    assertTrue(str_contains($diagnostics, '#[Every] method must belong to a registered provider'), $diagnostics);
});

test('scheduler runs interval tasks serially and stops cleanly after the current run', function (): void {
    $calls = 0;
    $task = new ScheduleTask('Probe::run', '1ms', static function (ScheduleRunContext $context) use (&$calls): void {
        $calls++;
    });
    ob_start();
    (new Scheduler())->run(
        [$task],
        new DateTimeZone('UTC'),
        static function () use (&$calls): bool {
            return $calls === 0;
        },
    );
    ob_end_clean();

    assertSame(1, $calls);
});

test('scheduler persists an occurrence and retries it with a stable run ID', function (): void {
    if (!extension_loaded('pdo_sqlite')) {
        return;
    }

    $database = PdoDatabase::fromDsn('sqlite::memory:');
    $store = new PdoScheduleStore($database, new Config(['scheduler' => ['table' => 'scheduler_retry_test']]));
    $store->install();
    $contexts = [];
    $task = new ScheduleTask('Probe::persist', '1ms', static function (ScheduleRunContext $context) use (&$contexts): void {
        $contexts[] = $context;
        if ($context->attempt === 1) {
            throw new \RuntimeException('retry me');
        }
    });

    ob_start();
    (new Scheduler())->run(
        [$task],
        new DateTimeZone('UTC'),
        static function () use (&$contexts): bool {
            return count($contexts) < 2;
        },
        $store,
        1,
        [0],
    );
    ob_end_clean();

    assertSame(2, count($contexts));
    assertSame(1, $contexts[0]->attempt);
    assertSame(2, $contexts[1]->attempt);
    assertSame($contexts[0]->runId, $contexts[1]->runId);
    assertSame('000', substr($contexts[0]->scheduledAt->format('u'), 3));
    $row = $database->fetchOne('SELECT status, attempts FROM scheduler_retry_test');
    assertSame('succeeded', $row['status'] ?? null);
    assertSame(2, (int) ($row['attempts'] ?? 0));
});

test('schedule:work reports an app with no compiled scheduled methods', function (): void {
    [$root] = buildProject('schedule-cli-empty', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module]
final class AppModule {}
PHP,
    ]);

    $result = runCommand([
        PHP_BINARY,
        repositoryRoot() . '/bin/stride',
        'schedule:work',
        '--root',
        $root,
    ]);
    assertSame(1, $result['code']);
    assertTrue(str_contains($result['stderr'], 'no compiled #[Every] methods'));
});
