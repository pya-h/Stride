<?php

declare(strict_types=1);

namespace Stride\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use Stride\Compiler\Diagnostics;
use Stride\Compiler\DiscoveredClass;
use Stride\Compiler\GeneratorContext;
use Stride\Queue\Attributes\Job;
use Stride\Queue\Compiler\QueueMetadataGenerator;
use Stride\Queue\Drivers\DatabaseQueueDriver;
use Stride\Queue\Drivers\InMemoryQueueDriver;
use Stride\Queue\JobCatalog;
use Stride\Queue\Queue;
use Stride\Queue\QueueDriver;
use Stride\Queue\QueueLeaseException;
use Stride\Queue\QueueMessage;
use Stride\Queue\QueuePayloadException;
use Stride\Queue\QueueWorker;
use Stride\Queue\QueueWorkResult;

use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\assertTrue;
use function Stride\Tests\buildProject;
use function Stride\Tests\project;
use function Stride\Tests\test;

enum QueueTestStatus: string
{
    case Ready = 'ready';
}

final readonly class QueueTestDetails
{
    public function __construct(public string $region) {}
}

final class QueueTestMailer
{
    /** @var list<array{int, string, string, string}> */
    public array $sent = [];

    public int $failuresRemaining = 0;

    public function send(int $userId, string $region, string $status, string $when): void
    {
        if ($this->failuresRemaining > 0) {
            $this->failuresRemaining--;
            throw new \RuntimeException('temporary mail transport failure');
        }
        $this->sent[] = [$userId, $region, $status, $when];
    }
}

#[Job(tries: 3, backoff: [0, 0], queue: 'mail')]
final readonly class QueueTestSendMail
{
    /** @param array<array-key, mixed> $labels */
    public function __construct(
        public int $userId,
        public QueueTestDetails $details,
        public QueueTestStatus $status,
        public DateTimeImmutable $sendAt,
        public array $labels,
    ) {}

    public function handle(QueueTestMailer $mailer): void
    {
        $mailer->send(
            $this->userId,
            $this->details->region,
            $this->status->value,
            $this->sendAt->format('c'),
        );
    }
}

#[Job]
final readonly class QueueTestUnserialisable
{
    public function __construct(public \Closure $callback) {}

    public function handle(): void {}
}

#[Job]
final readonly class QueueTestEmpty
{
    public function __construct() {}

    public function handle(): void {}
}

#[Job]
final readonly class QueueTestUnregisteredDependency
{
    public function __construct() {}

    public function handle(QueueTestMailer $mailer): void {}
}

#[Job]
final readonly class QueueTestMissingHandle {}


final class QueueTestLeaseDriver implements QueueDriver
{
    public function __construct(private readonly QueueMessage $message) {}

    public function enqueue(string $id, string $queue, string $job, string $payload, int $availableAt): void {}

    public function reserve(string $queue, string $worker, int $leaseSeconds): QueueMessage
    {
        return $this->message;
    }

    public function acknowledge(string $id, string $worker): void
    {
        throw new QueueLeaseException('queue lease was stolen');
    }

    public function release(string $id, string $worker, int $availableAt, string $error): void
    {
        throw new QueueLeaseException('queue lease was stolen');
    }

    public function fail(string $id, string $worker, int $failedAt, string $error): void
    {
        throw new QueueLeaseException('queue lease was stolen');
    }
}

function queueTestCatalog(): JobCatalog
{
    $diagnostics = new Diagnostics();
    $artifacts = (new QueueMetadataGenerator())->generate(new GeneratorContext(
        root: '.',
        config: [],
        discovered: [
            new DiscoveredClass(QueueTestDetails::class, __FILE__, __LINE__, 'class'),
            new DiscoveredClass(QueueTestSendMail::class, __FILE__, __LINE__, 'class'),
            new DiscoveredClass(QueueTestEmpty::class, __FILE__, __LINE__, 'class'),
        ],
        diagnostics: $diagnostics,
        serviceTypes: [QueueTestMailer::class => QueueTestMailer::class],
    ));
    if ($diagnostics->hasErrors()) {
        throw new \RuntimeException('Queue test metadata failed to compile.');
    }

    $root = project('queue-catalog', []);
    $file = $root . '/jobs.php';
    file_put_contents($file, $artifacts['var/cache/stride/jobs.php']);

    return JobCatalog::fromFile($file);
}

test('queue metadata generator compiles typed payloads and handler dependencies', function (): void {
    $catalog = queueTestCatalog();
    $emptyPayload = $catalog->encode(new QueueTestEmpty());
    assertSame('{}', $emptyPayload['payload']);
    assertSame(QueueTestEmpty::class, $catalog->decode(QueueTestEmpty::class, $emptyPayload['payload'])::class);
    assertThrows(QueuePayloadException::class, static fn () => $catalog->decode(QueueTestEmpty::class, '[]'));

    $date = (new DateTimeImmutable('2026-10-25T00:30:00.654321Z'))->setTimezone(new DateTimeZone('Europe/Paris'));
    $job = new QueueTestSendMail(
        42,
        new QueueTestDetails('eu-west'),
        QueueTestStatus::Ready,
        $date,
        ['urgent', 2, true],
    );
    $driver = new InMemoryQueueDriver();
    assertThrows(\InvalidArgumentException::class, static fn () => $driver->reserve('mail', str_repeat('w', 256), 1));
    $queue = new Queue($driver, $catalog);

    $id = $queue->dispatch($job);
    $messages = $driver->messages();
    assertSame(1, count($messages));
    assertSame($id, $messages[0]['id']);
    assertSame(QueueTestSendMail::class, $messages[0]['job']);
    assertSame(42, json_decode($messages[0]['payload'], true, 512, JSON_THROW_ON_ERROR)['userId']);
    $roundTrip = $catalog->decode(QueueTestSendMail::class, $messages[0]['payload']);
    if (!$roundTrip instanceof QueueTestSendMail) {
        throw new \RuntimeException('Expected the compiled job type after payload hydration.');
    }
    assertSame($date->format('U.u'), $roundTrip->sendAt->format('U.u'));
    assertSame('Europe/Paris', $roundTrip->sendAt->getTimezone()->getName());

    $recursive = [];
    $recursive['self'] = &$recursive;
    $recursiveJob = new QueueTestSendMail(43, new QueueTestDetails('eu-west'), QueueTestStatus::Ready, $date, $recursive);
    assertThrows(QueuePayloadException::class, static fn () => $catalog->encode($recursiveJob));

    $mailer = new QueueTestMailer();
    $worker = new QueueWorker($driver, $catalog, static fn (string $type): object => match ($type) {
        QueueTestMailer::class => $mailer,
        default => throw new \InvalidArgumentException('unexpected service'),
    });
    $result = $worker->runOnce('mail', 'worker-a');

    if (!$result instanceof QueueWorkResult) {
        throw new \RuntimeException('Expected a processed queue result.');
    }
    assertSame('processed', $result->outcome);
    assertSame([[42, 'eu-west', 'ready', $date->format('c')]], $mailer->sent);
    assertSame([], $driver->messages());
});

test('queue metadata generator rejects unserialisable payload fields and unregistered handler services', function (): void {
    $diagnostics = new Diagnostics();
    (new QueueMetadataGenerator())->generate(new GeneratorContext(
        root: '.',
        config: [],
        discovered: [
            new DiscoveredClass(QueueTestUnserialisable::class, __FILE__, __LINE__, 'class'),
            new DiscoveredClass(QueueTestUnregisteredDependency::class, __FILE__, __LINE__, 'class'),
            new DiscoveredClass(QueueTestMissingHandle::class, __FILE__, __LINE__, 'class'),
        ],
        diagnostics: $diagnostics,
    ));

    assertTrue($diagnostics->hasErrors());
    $messages = array_map(static fn ($diagnostic): string => $diagnostic->message, $diagnostics->all());
    assertTrue(str_contains(implode("\n", $messages), 'closures cannot be serialized'));
    assertTrue(str_contains(implode("\n", $messages), 'dependency is not worker-scoped or registered'));
    assertTrue(str_contains(implode("\n", $messages), 'job class must define a handle() method'));
});

test('queue worker retries failures and marks exhausted messages failed', function (): void {
    $catalog = queueTestCatalog();
    $driver = new InMemoryQueueDriver();
    $id = 'retryable-job';
    $driver->enqueue(
        $id,
        'mail',
        QueueTestSendMail::class,
        '{"userId":7,"details":{"region":"us-east"},"status":"ready","sendAt":{"__stride_datetime":1,"value":"2026-01-02T03:04:05.000000+00:00","timezone":"UTC"},"labels":[]}',
        time(),
    );
    $mailer = new QueueTestMailer();
    $mailer->failuresRemaining = 1;
    $worker = new QueueWorker($driver, $catalog, static fn (string $type): object => $mailer);

    $first = $worker->runOnce('mail', 'worker-a');
    assertSame('released', $first?->outcome);
    $retried = $worker->runOnce('mail', 'worker-a');
    assertSame('processed', $retried?->outcome);
    assertSame(1, count($mailer->sent));

    $badPayloadId = 'bad-payload';
    $driver->enqueue($badPayloadId, 'mail', QueueTestSendMail::class, '{"userId":"wrong"}', time());
    $failed = null;
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $failed = $worker->runOnce('mail', 'worker-a');
    }

    assertSame('failed', $failed?->outcome);
    assertSame($badPayloadId, $failed?->id);
    assertSame($badPayloadId, $driver->messages()[0]['id']);
    assertTrue($driver->messages()[0]['failed_at'] !== null);
});

test('database queue driver installs, claims, releases, and acknowledges jobs', function (): void {
    if (!extension_loaded('pdo_sqlite')) {
        return;
    }
    $database = new \Stride\Db\PdoDatabase(new \Stride\Config\Config([
        'database' => ['default' => 'queue', 'connections' => ['queue' => ['dsn' => 'sqlite::memory:']]],
    ]));
    $driver = new DatabaseQueueDriver($database, new \Stride\Config\Config(['queue' => ['table' => 'order']]));
    $driver->install();
    $driver->install();
    $driver->enqueue('one', 'mail', QueueTestSendMail::class, '{}', time());
    assertThrows(\InvalidArgumentException::class, static fn () => new DatabaseQueueDriver(
        $database,
        new \Stride\Config\Config(['queue' => 'invalid']),
    ));
    assertThrows(\InvalidArgumentException::class, static fn () => new DatabaseQueueDriver(
        $database,
        new \Stride\Config\Config(['queue' => ['table' => 'queue_jobs; DROP TABLE users']]),
    ));

    $message = $driver->reserve('mail', 'worker-a', 30);
    if ($message === null) {
        throw new \RuntimeException('Expected a reserved database queue message.');
    }
    assertSame(1, $message->attempts);
    assertThrows(\Stride\Queue\QueueLeaseException::class, static fn () => $driver->acknowledge('one', 'worker-b'));
    $driver->release('one', 'worker-a', time(), 'temporary');

    $retried = $driver->reserve('mail', 'worker-b', 30);
    if ($retried === null) {
        throw new \RuntimeException('Expected the released database queue message.');
    }
    assertSame(2, $retried->attempts);
    $driver->acknowledge('one', 'worker-b');
    assertSame(null, $driver->reserve('mail', 'worker-c', 30));
});

test('compiled application resolves only worker-scoped services', function (): void {
    [$root, $result] = buildProject('worker-service-resolver', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(providers: [QueueResolverService::class])]
final class AppModule {}
PHP,
        'app/QueueResolverService.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

final class QueueResolverService {}
PHP,
    ]);
    require_once $root . '/var/cache/stride/app.php';
    $class = $result->namespace . '\\CompiledApp';
    $app = $class::create([]);
    $service = $result->graph->appNamespace . 'QueueResolverService';

    assertSame($service, $app->resolveService($service)::class);
    assertTrue($app->resolveService(\Stride\Config\Config::class) instanceof \Stride\Config\Config);
    assertThrows(\InvalidArgumentException::class, static fn () => $app->resolveService('Unknown\\Service'));
});

test('queue worker reports stale leases from acknowledge, release and fail without throwing', function (): void {
    $catalog = queueTestCatalog();

    $processed = (new QueueWorker(
        new QueueTestLeaseDriver(new QueueMessage('job-ack', 'mail', QueueTestEmpty::class, '{}', 1)),
        $catalog,
        static fn (string $type): object => throw new \InvalidArgumentException('unexpected service'),
    ))->runOnce('mail', 'worker-a');
    assertSame('stale', $processed?->outcome);
    assertSame('job-ack', $processed?->id);
    assertTrue(str_contains((string) $processed?->error, 'queue lease was stolen'));

    $mailer = new QueueTestMailer();
    $mailer->failuresRemaining = 1;
    $released = (new QueueWorker(
        new QueueTestLeaseDriver(new QueueMessage(
            'job-release',
            'mail',
            QueueTestSendMail::class,
            '{"userId":7,"details":{"region":"us-east"},"status":"ready","sendAt":{"__stride_datetime":1,"value":"2026-01-02T03:04:05.000000+00:00","timezone":"UTC"},"labels":[]}',
            1,
        )),
        $catalog,
        static fn (string $type): object => $mailer,
    ))->runOnce('mail', 'worker-a');
    assertSame('stale', $released?->outcome);
    assertSame('job-release', $released?->id);

    $failed = (new QueueWorker(
        new QueueTestLeaseDriver(new QueueMessage('job-fail', 'mail', 'App\\UnknownJob', '{}', 1)),
        $catalog,
        static fn (string $type): object => throw new \InvalidArgumentException('unexpected service'),
    ))->runOnce('mail', 'worker-a');
    assertSame('stale', $failed?->outcome);
    assertSame('job-fail', $failed?->id);
});

test('queue catalog rejects scalar json payloads and non-canonical datetimes', function (): void {
    $catalog = queueTestCatalog();
    assertThrows(\Stride\Queue\QueuePayloadException::class, static fn () => $catalog->decode(
        QueueTestSendMail::class,
        '{"userId":7,"details":{"region":"us-east"},"status":"ready","sendAt":{"__stride_datetime":1,"value":"2026-01-02T03:04:05.000000+00:00","timezone":"UTC"},"labels":"not-an-array"}',
    ));
    assertThrows(\Stride\Queue\QueuePayloadException::class, static fn () => $catalog->decode(
        QueueTestSendMail::class,
        '{"userId":7,"details":{"region":"us-east"},"status":"ready","sendAt":{"__stride_datetime":1,"value":"now","timezone":"UTC"},"labels":[]}',
    ));
});

test('in-memory queue driver reserves earliest available_at first', function (): void {
    $driver = new InMemoryQueueDriver();
    $now = time();
    $driver->enqueue('later', 'mail', QueueTestEmpty::class, '{}', $now - 1);
    $driver->enqueue('earlier', 'mail', QueueTestEmpty::class, '{}', $now - 10);

    assertSame('earlier', $driver->reserve('mail', 'w1', 30)?->id);
    assertSame('later', $driver->reserve('mail', 'w1', 30)?->id);
});
