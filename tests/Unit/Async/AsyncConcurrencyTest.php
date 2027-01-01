<?php

declare(strict_types=1);

use Stride\Async\AggregateAsyncException;
use Stride\Async\CancellationToken;
use Stride\Async\Concurrency\Channel;
use Stride\Async\Concurrency\Semaphore;
use Stride\Async\Concurrency\TaskGroup;
use Stride\Async\Swoole\SwooleCompat;
use Stride\Async\Swoole\SwooleServerRuntime;
use Stride\Async\TimeoutException;
use Stride\Http\Response;

use function Stride\Tests\assertFalse;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\assertTrue;
use function Stride\Tests\test;

test('async-pkg: Channel enforces capacity, FIFO order and close semantics', function (): void {
    assertThrows(InvalidArgumentException::class, static fn () => new Channel(0));

    $channel = new Channel(2);
    assertSame(2, $channel->capacity());
    assertTrue($channel->isEmpty());
    assertTrue($channel->push('a'));
    assertTrue($channel->push('b'));
    assertTrue($channel->isFull());
    assertFalse($channel->push('c'));

    assertSame('a', $channel->pop());
    assertSame('b', $channel->pop());
    assertFalse($channel->pop());

    $channel->close();
    assertTrue($channel->isClosed());
    assertFalse($channel->push('after-close'));
});

test('async-pkg: Semaphore limits permits and releases on exception', function (): void {
    assertThrows(InvalidArgumentException::class, static fn () => new Semaphore(0));

    $sem = new Semaphore(2);
    assertSame(2, $sem->limit());
    assertTrue($sem->acquire());
    assertTrue($sem->acquire());
    assertFalse($sem->acquire());
    assertSame(0, $sem->available());

    $sem->release();
    assertSame(1, $sem->available());

    assertThrows(RuntimeException::class, static function () use ($sem): void {
        $sem->run(static function (): never {
            throw new RuntimeException('boom');
        });
    });
    assertSame(1, $sem->available(), 'permit must be released after failure');

    $sem->release();
    assertSame(2, $sem->available());
    assertThrows(TimeoutException::class, static function (): void {
        $one = new Semaphore(1);
        $one->acquire();
        $one->run(static fn (): int => 1);
    });
});

test('async-pkg: TaskGroup joins keyed results, cancels on failFast and aggregates errors', function (): void {
    $results = TaskGroup::run(static function (TaskGroup $scope): void {
        $scope->spawn(static fn (CancellationToken $t): string => 'inside', 'k');
    });
    assertSame(['k' => 'inside'], $results);

    $group = new TaskGroup(failFast: true);
    $group->spawn(static fn (CancellationToken $t): string => 'first', 'a');
    $group->spawn(static fn (CancellationToken $t): string => 'second', 'b');
    assertSame(['a' => 'first', 'b' => 'second'], $group->join());

    $seenCancel = false;
    $failing = new TaskGroup(failFast: true);
    $failing->spawn(static function (): never {
        throw new RuntimeException('boom-1');
    }, 'first');
    $failing->spawn(static function (CancellationToken $t) use (&$seenCancel): string {
        $seenCancel = $t->isCancelled();

        return 'should-not-run';
    }, 'second');
    assertThrows(RuntimeException::class, static fn () => $failing->join());
    assertFalse($seenCancel, 'failFast stops sequential sibling before execution');
    assertTrue($failing->token()->isCancelled());

    $multi = new TaskGroup(failFast: false);
    $multi->spawn(static function (): never {
        throw new RuntimeException('err-a');
    }, 'a');
    $multi->spawn(static function (): never {
        throw new InvalidArgumentException('err-b');
    }, 'b');
    $multi->spawn(static fn (): string => 'ok', 'c');

    $caught = assertThrows(AggregateAsyncException::class, static fn () => $multi->join());
    assertSame(['a', 'b'], array_keys($caught->exceptions));

    // original scope error must not be masked by sibling cancellation errors
    $scopeError = assertThrows(LogicException::class, static function (): void {
        TaskGroup::run(static function (TaskGroup $scope): never {
            $scope->spawn(static function (): string {
                return 'child';
            }, 'child');
            throw new LogicException('scope failed first');
        });
    });
    assertSame('scope failed first', $scopeError->getMessage());
});

test('async-pkg: SwooleServerRuntime converts requests and streams chunks incrementally', function (): void {
    $rawRequest = new class () {
        /** @var array<string, string> */
        public array $server = [
            'request_method' => 'POST',
            'request_uri' => '/events?stream=1',
            'query_string' => 'stream=1',
            'remote_addr' => '10.0.0.5',
        ];
        /** @var array<string, string> */
        public array $header = ['X-Request-Id' => 'req-7', 'Content-Type' => 'application/json'];
        /** @var array<string, string> */
        public array $get = ['stream' => '1'];

        public function rawContent(): string
        {
            return '{"ok":true}';
        }
    };

    $req = SwooleServerRuntime::convertRequest($rawRequest);
    assertSame('POST', $req->method);
    assertSame('/events', $req->path);
    assertSame(['stream' => '1'], $req->query);
    assertSame('req-7', $req->headers['x-request-id'] ?? null);
    assertSame('{"ok":true}', $req->body);
    assertSame('10.0.0.5', $req->remoteIp);

    $recorder = new class () {
        public int $statusCode = 0;
        /** @var array<string, string> */
        public array $headers = [];
        /** @var list<string> */
        public array $chunks = [];
        public string $ended = '';

        public function status(int $status): void
        {
            $this->statusCode = $status;
        }

        public function header(string $name, string $value): void
        {
            $this->headers[$name] = $value;
        }

        public function write(string $chunk): bool
        {
            $this->chunks[] = $chunk;

            return true;
        }

        public function end(string $content): void
        {
            $this->ended = $content;
        }
    };

    $stream = Response::stream(
        (static function (): Generator {
            yield "data: one\n\n";
            yield "data: two\n\n";
        })(),
        200,
        ['content-type' => 'text/event-stream'],
    );
    SwooleServerRuntime::emitResponse($recorder, 'GET', $stream);
    assertSame(200, $recorder->statusCode);
    assertSame('text/event-stream', $recorder->headers['content-type']);
    assertSame(["data: one\n\n", "data: two\n\n"], $recorder->chunks);
    assertSame('', $recorder->ended);

    $headRecorder = clone $recorder;
    $headRecorder->chunks = [];
    SwooleServerRuntime::emitResponse($headRecorder, 'HEAD', Response::text('hello'));
    assertSame([], $headRecorder->chunks);
    assertSame('', $headRecorder->ended);

    $noContentRecorder = clone $recorder;
    $noContentRecorder->chunks = [];
    SwooleServerRuntime::emitResponse($noContentRecorder, 'GET', Response::empty(204));
    assertSame(204, $noContentRecorder->statusCode);
    assertSame('', $noContentRecorder->ended);

    assertSame(SwooleCompat::isLoaded(), (new SwooleServerRuntime())->isAvailable());
});

test('async-pkg: SwooleCompat enables hooks on legacy and Swoole 6 signatures', function (): void {
    if (!SwooleCompat::isLoaded()) {
        return;
    }

    $runtimeClass = SwooleCompat::namespacePrefix() . 'Runtime';
    if (!method_exists($runtimeClass, 'getHookFlags')) {
        return;
    }

    $previous = $runtimeClass::getHookFlags();
    try {
        SwooleCompat::enableHooks();
        if (SwooleCompat::hookAllFlag() !== 0) {
            assertSame(SwooleCompat::hookAllFlag(), $runtimeClass::getHookFlags());
        }
    } finally {
        $runtimeClass::setHookFlags($previous);
    }
});
