<?php

declare(strict_types=1);

use Stride\Async\AggregateAsyncException;
use Stride\Async\Async;
use Stride\Async\AsyncRuntime;
use Stride\Async\CancellationToken;
use Stride\Async\Context;
use Stride\Async\SyncRuntime;
use Stride\Async\TimeoutException;
use Stride\Db\PdoDatabase;

use function Stride\Tests\assertFalse;
use function Stride\Tests\assertNull;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\assertTrue;
use function Stride\Tests\test;

test('async: default runtime is zero-overhead SyncRuntime', function (): void {
    Async::reset();

    assertFalse(Async::isAsync());
    assertSame(0, Async::currentId());
    assertSame(SyncRuntime::instance(), Async::runtime());
    assertFalse(Context::hasAny());
});

test('async: SyncRuntime all, race, map and spawn preserve keys and results', function (): void {
    Async::reset();

    $all = Async::all([
        'user' => static fn (): string => 'ada',
        'score' => static fn (): int => 42,
    ]);
    assertSame(['user' => 'ada', 'score' => 42], $all);

    $race = Async::race([
        'first' => static fn (): string => 'won',
        'second' => static function (): never {
            throw new RuntimeException('should not run on sync');
        },
    ]);
    assertSame('won', $race);

    $mapped = Async::map(['a' => 2, 'b' => 5], static fn (int $n, int|string $k): string => $k . ':' . ($n * 10), 2);
    assertSame(['a' => 'a:20', 'b' => 'b:50'], $mapped);

    assertSame('ok', Async::spawn(static fn (): string => 'ok'));

    assertThrows(InvalidArgumentException::class, static function (): void {
        Async::race([]);
    });

    assertThrows(InvalidArgumentException::class, static function (): void {
        Async::map([1], static fn (int $n): int => $n, -1);
    });
});

test('async: SyncRuntime defer runs LIFO and reports first failure after draining all', function (): void {
    Async::reset();

    $order = [];
    Async::defer(static function () use (&$order): void {
        $order[] = 'first';
    });
    Async::defer(static function () use (&$order): never {
        $order[] = 'second';
        throw new RuntimeException('defer boom');
    });
    Async::defer(static function () use (&$order): void {
        $order[] = 'third';
    });

    $error = null;
    try {
        SyncRuntime::flushPendingDefers();
    } catch (RuntimeException $e) {
        $error = $e;
    }

    assertSame(['third', 'second', 'first'], $order);
    assertTrue($error !== null && $error->getMessage() === 'defer boom');
    assertFalse(SyncRuntime::hasPendingDefers());
});

test('async: SyncRuntime timeout throws TimeoutException when exceeded', function (): void {
    Async::reset();

    assertSame(7, Async::timeout(0.0, static fn (): int => 7));

    assertThrows(InvalidArgumentException::class, static function (): void {
        Async::timeout(-0.1, static fn (): int => 1);
    });

    assertThrows(TimeoutException::class, static function (): void {
        Async::timeout(0.005, static function (): int {
            Async::sleep(0.02);

            return 1;
        });
    });
});

test('async: Context stays lazy and isolates by runtime currentId', function (): void {
    Async::reset();

    assertFalse(Context::hasAny());
    assertSame('fallback', Context::get('missing', 'fallback'));
    assertFalse(Context::hasAny(), 'reading missing key must not allocate store');

    Context::set('request_id', 'r-1');
    assertTrue(Context::has('request_id'));
    assertSame('r-1', Context::get('request_id'));

    $fake = new class () implements AsyncRuntime {
        public function isAsync(): bool
        {
            return true;
        }

        public function currentId(): int
        {
            return 99;
        }

        public function defer(callable $callback): void
        {
            $callback();
        }

        public function sleep(float $seconds): void {}

        public function all(array $tasks): array
        {
            return [];
        }

        public function race(array $tasks): mixed
        {
            return null;
        }

        public function map(iterable $items, callable $fn, int $concurrency = 0): array
        {
            return [];
        }

        public function timeout(float $seconds, callable $task): mixed
        {
            return $task();
        }

        public function spawn(callable $task): mixed
        {
            return $task();
        }
    };

    Async::setRuntime($fake);
    assertNull(Context::get('request_id'));
    Context::set('request_id', 'r-99');
    assertSame('r-99', Context::get('request_id'));
    Context::clear();
    assertNull(Context::get('request_id'));

    Async::setRuntime(null);
    assertSame('r-1', Context::get('request_id'));
    Context::forget('request_id');
    assertFalse(Context::hasAny());
});

test('async: CancellationToken propagates to children and runs listeners once', function (): void {
    $parent = new CancellationToken();
    $child = $parent->child();

    $calls = [];
    $child->onCancel(static function (?string $reason) use (&$calls): void {
        $calls[] = $reason;
    });

    $parent->cancel('client disconnected');
    $parent->cancel('duplicate');

    assertTrue($parent->isCancelled());
    assertTrue($child->isCancelled());
    assertSame('client disconnected', $child->reason());
    assertSame(['client disconnected'], $calls);

    $threw = false;
    try {
        $child->throwIfCancelled();
    } catch (RuntimeException $e) {
        $threw = str_contains($e->getMessage(), 'client disconnected');
    }
    assertTrue($threw);

    // late listener fires immediately
    $late = null;
    $child->onCancel(static function (?string $reason) use (&$late): void {
        $late = $reason;
    });
    assertSame('client disconnected', $late);
});

test('async: AggregateAsyncException preserves keyed exceptions', function (): void {
    $a = new RuntimeException('first failure');
    $b = new InvalidArgumentException('second failure');
    $aggregate = new AggregateAsyncException(['a' => $a, 'b' => $b]);

    assertSame(['a' => $a, 'b' => $b], $aggregate->exceptions);
    assertSame($a, $aggregate->getPrevious());
    assertTrue(str_contains($aggregate->getMessage(), '2 concurrent tasks failed'));
});

test('db: PdoDatabase driverName parses DSN without forcing connection', function (): void {
    $mysql = PdoDatabase::fromDsn('mysql:host=127.0.0.1;dbname=nonexistent;connect_timeout=1');
    assertSame('mysql', $mysql->driverName());

    $pgsql = PdoDatabase::fromDsn('PGSQL:host=127.0.0.1;dbname=nonexistent');
    assertSame('pgsql', $pgsql->driverName());

    $sqlite = PdoDatabase::fromDsn('sqlite:/tmp/does-not-need-to-be-opened-yet-' . uniqid() . '.db');
    assertSame('sqlite', $sqlite->driverName());
});

test('async: nested defers, Context::inheritable and CancellationToken weak child & error isolation', function (): void {
    Async::reset();

    $order = [];
    Async::defer(static function () use (&$order): void {
        $order[] = 'outer';
        Async::defer(static function () use (&$order): void {
            $order[] = 'inner';
        });
    });
    SyncRuntime::flushPendingDefers();
    assertSame(['outer', 'inner'], $order);

    Context::set('trace_id', 't-1');
    Context::setLocal('tx_handle', new stdClass());
    assertTrue(Context::getLocal('tx_handle') instanceof stdClass);
    assertSame(['trace_id' => 't-1'], Context::inheritable());
    Context::forgetLocal('tx_handle');
    assertNull(Context::getLocal('tx_handle'));
    Context::clear();

    $parent = new CancellationToken();
    $weakRef = WeakReference::create($parent->child());
    gc_collect_cycles();
    assertNull($weakRef->get(), 'parent token must not retain unreachable child tokens');

    $notified = [];
    $token = new CancellationToken();
    $token->onCancel(static function () use (&$notified): never {
        $notified[] = 'first';
        throw new RuntimeException('listener failure');
    });
    $token->onCancel(static function () use (&$notified): void {
        $notified[] = 'second';
    });
    $err = assertThrows(RuntimeException::class, static fn () => $token->cancel('stop'));
    assertSame('listener failure', $err->getMessage());
    assertSame(['first', 'second'], $notified);

    $active = new CancellationToken();
    Context::setLocal(CancellationToken::CONTEXT_KEY, $active);
    assertSame($active, CancellationToken::current());
    Context::clear();
    assertNull(CancellationToken::current());
});
