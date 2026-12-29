<?php

declare(strict_types=1);

use Stride\Config\Config;
use Stride\Db\PdoDatabase;
use Stride\Db\PdoScheduleStore;
use Stride\Scheduler\ScheduleStore;

use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\assertTrue;
use function Stride\Tests\buildProject;
use function Stride\Tests\test;

if (!extension_loaded('pdo_sqlite')) {
    return;
}

test('PDO scheduler store persists claims, retries, recovery and bounded history', function (): void {
    $now = new DateTimeImmutable('2026-01-01T00:00:00.123456Z');
    $scheduledAt = new DateTimeImmutable('2026-01-01T00:00:00.000000Z');
    $database = PdoDatabase::fromDsn('sqlite::memory:');
    $store = new PdoScheduleStore(
        $database,
        new Config(['scheduler' => ['table' => 'schedule_runs_test']]),
    );
    $store->install();
    $store->install();

    $scheduleId = 'App\\CleanupService::purge';
    assertTrue($store->acquire($scheduleId));
    $first = $store->claim($scheduleId, $scheduledAt, $now, 1);
    if ($first === null) {
        throw new RuntimeException('Expected to claim the initial schedule attempt.');
    }
    assertSame(1, $first->attempt);
    $retryAt = $now->modify('+5 seconds');
    assertTrue($retryAt instanceof DateTimeImmutable);
    $store->fail($first, $now, 'transient failure', $retryAt);
    $store->release($scheduleId);
    assertSame([], $store->due($now));

    $dueRetries = $store->due($retryAt);
    assertSame(1, count($dueRetries));
    assertSame($first->runId, $dueRetries[0]->runId);
    assertTrue($store->acquire($scheduleId));
    $second = $store->claim($scheduleId, $scheduledAt, $retryAt, 1);
    if ($second === null) {
        throw new RuntimeException('Expected to claim the due scheduler retry.');
    }
    assertSame($first->runId, $second->runId);
    assertSame(2, $second->attempt);
    $store->complete($second, $retryAt);
    $store->release($scheduleId);
    assertSame([], $store->due($retryAt));
    $history = $database->fetchOne(
        'SELECT status, attempts, last_error FROM schedule_runs_test WHERE id = ?',
        [$first->runId],
    );
    assertSame('succeeded', $history['status'] ?? null);
    assertSame(2, (int) ($history['attempts'] ?? 0));
    assertSame('transient failure', $history['last_error'] ?? null);

    $newScheduledAt = $scheduledAt->modify('+1 minute');
    assertTrue($newScheduledAt instanceof DateTimeImmutable);
    assertTrue($store->acquire($scheduleId));
    $interrupted = $store->claim($scheduleId, $newScheduledAt, $now, 1);
    if ($interrupted === null) {
        throw new RuntimeException('Expected to claim the interrupted schedule occurrence.');
    }
    $store->release($scheduleId);

    $recoverable = $store->due($now);
    assertSame(1, count($recoverable));
    assertTrue($store->acquire($scheduleId));
    $recovered = $store->claim($scheduleId, $newScheduledAt, $retryAt, 1);
    if ($recovered === null) {
        throw new RuntimeException('Expected to reclaim the interrupted schedule occurrence.');
    }
    assertSame(2, $recovered->attempt);
    $store->complete($recovered, $retryAt);
    $store->release($scheduleId);

    assertTrue($store->acquire($scheduleId));
    assertSame(null, $store->claim($scheduleId, $scheduledAt, $retryAt, 1));
    $store->release($scheduleId);
    assertSame(2, $store->pruneCompletedBefore($retryAt->modify('+1 second')));
});

test('PDO scheduler store validates the configured table identifier', function (): void {
    $database = PdoDatabase::fromDsn('sqlite::memory:');
    assertThrows(
        InvalidArgumentException::class,
        static fn () => new PdoScheduleStore($database, new Config(['scheduler' => ['table' => 'runs; DROP TABLE users']])),
    );
});

test('compiled applications can resolve the configured PDO schedule store', function (): void {
    [$root, $result] = buildProject('schedule-store-di', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;
use Stride\Db\Database;
use Stride\Db\PdoDatabase;
use Stride\Db\PdoScheduleStore;
use Stride\Scheduler\ScheduleStore;

#[Module(
    providers: [PdoDatabase::class, PdoScheduleStore::class],
    bindings: [
        Database::class => PdoDatabase::class,
        ScheduleStore::class => PdoScheduleStore::class,
    ],
)]
final class AppModule {}
PHP,
    ], [
        'database' => [
            'default' => 'app',
            'connections' => ['app' => ['dsn' => 'sqlite::memory:']],
        ],
    ]);

    $application = \Stride\Application::create($result->graph->appModule, $root);
    $store = $application->resolveService(ScheduleStore::class);
    if (!$store instanceof PdoScheduleStore) {
        throw new RuntimeException('Expected to resolve the configured PDO schedule store.');
    }
    $store->install();
});
