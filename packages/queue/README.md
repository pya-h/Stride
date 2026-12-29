# `stride/queue`

Typed, at-least-once background jobs for Stride. This optional package uses
`stride/db` for its PDO driver; the framework core and HTTP request path do not
load queue code unless the app configures it.

## Setup

Install `stride/queue` and its `stride/db` dependency, then configure the queue
metadata generator and CLI command provider:

```php
use Stride\Queue\Cli\QueueCommandProvider;
use Stride\Queue\Compiler\QueueMetadataGenerator;

return [
    'generators' => [QueueMetadataGenerator::class],
    'cli' => ['providers' => [QueueCommandProvider::class]],
];
```

Bind `Stride\Queue\QueueDriver` to
`Stride\Queue\Drivers\DatabaseQueueDriver` in a module. The driver takes
`Stride\Db\Database` and `Stride\Config\Config`; bind `Database` to
`PdoDatabase` and ensure the database connection is configured. The default
table is `stride_queue_jobs`; set `queue.table` to a custom identifier if
needed. Both the module's driver and `queue:install` read that setting. Build
the app before dispatching or starting a worker:

```bash
stride build
stride queue:install
stride queue:work --queue default
```

`queue:install` is idempotent and creates `stride_queue_jobs` (or the configured
queue table) plus the index used to claim available work. It does not create or
modify application tables.

## Jobs and dispatch

```php
use Stride\Queue\Attributes\Job;

#[Job(tries: 3, backoff: [1, 5, 30], queue: 'mail')]
final readonly class SendWelcomeEmail
{
    public function __construct(public int $userId) {}

    public function handle(Mailer $mailer): void
    {
        $mailer->sendWelcome($this->userId);
    }
}
```

Register the `QueueMetadataGenerator` and compile. The compiler checks the
payload shape, required constructor fields, retry settings and handler
dependencies against worker-scoped services and bindings. `Queue::dispatch()`
accepts the typed job object; inject the configured `QueueDriver` and load
`JobCatalog` from the generated `var/cache/stride/jobs.php` artifact.

The payload is encoded as JSON. It never uses PHP object deserialization.
Payload fields must be required public readonly constructor-promoted
properties. Supported values are `int`, `float`, `string`, `bool`, JSON-safe
arrays, backed enums, `DateTimeImmutable`, and recursively nested final
readonly DTOs with the same field rules. `array` item types are not expressible
in PHP's native declaration, so nested arrays are checked at dispatch; objects,
resources, closures, non-finite floats, invalid UTF-8 and arrays deeper than 64
levels cannot be encoded. Keep payloads small: pass entity IDs and load large
data in the handler rather than serializing full records or file contents. The
current API has no payload-byte cap.

The job `handle()` must be public, instance-based and return `void`. Its
parameters must be registered worker-scoped services or bindings. Request
scope is intentionally rejected: a background job has no HTTP request
lifecycle.

## Delivery and operations

`tries` is the maximum number of attempts including the first execution.
`backoff` contains delays in seconds; the final delay repeats for later
attempts. An empty backoff retries immediately. Exhausted messages and malformed
payloads remain in the database queue table with their last error. Failed rows
are not automatically deleted.

The compiled job class and payload fields are the queue schema. Keep job class
names, constructor field names and field types compatible until pending messages
have drained; there is no payload versioning or upcaster yet. Incompatible
deployments cause old payloads to fail hydration and eventually enter the
failed state.

Delivery is at least once. If a worker dies after performing a side effect but
before acknowledgement, the message becomes visible after the lease and may
run again. Make handlers idempotent, use a unique operation key, or coordinate
database changes and publication through an outbox. Configure `--lease` above
the longest expected handler runtime; automatic lease renewal is not provided.
The PDO driver stores epoch seconds from PHP workers, so synchronize clocks
across hosts; clock skew can make jobs appear due early or leases expire early.

```bash
stride queue:work --queue mail --once
stride queue:work --queue mail --max-jobs 500 --sleep 2 --lease 180
```

Ctrl-C and SIGTERM stop the polling loop when `pcntl` is available. The worker
does not interrupt a handler that is currently running.

## Performance boundary

Dispatch adds JSON encoding and one database insert only to code paths that
explicitly dispatch a job; it does not add work to unrelated HTTP requests.
Workers poll outside the request process. A successful database reservation
uses a candidate read, an atomic conditional claim and a message read; idle
polling sleeps one second by default. These are correctness-oriented baseline
semantics, not throughput claims: benchmark against the target database,
payload sizes and worker concurrency before production sizing. The queue
package does not change the Rust HTTP transport path.

`InMemoryQueueDriver` is a process-local implementation for tests. Tests can
dispatch, run `QueueWorker::runOnce()` synchronously and inspect retained or
failed messages without a database.

## Driver availability

The package currently ships the PDO database driver and in-memory test driver.
Redis and SQS adapters are deferred: this environment has no `ext-redis`, no
AWS SDK, and no verified broker/cloud visibility or redrive configuration.
The `QueueDriver` contract is the extension boundary; an adapter must preserve
the documented lease, acknowledgement, retry and at-least-once semantics.
