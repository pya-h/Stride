# Service scheduling

Stride compiles `#[Every]` methods into the application artifact and runs them
in a dedicated PHP CLI process. Scheduled methods stay on normal worker-scoped
providers, so constructor-injected services, configuration and database/ORM
bindings are the same compiled service graph used by the application.

## Define a scheduled provider

Register the provider in a module as usual:

```php
use Stride\Attributes\Every;
use Stride\Attributes\Module;
use Stride\Attributes\Provider;
use Stride\Scheduler\ScheduleRunContext;

#[Module(providers: [CleanupService::class])]
final class AppModule {}

#[Provider]
final class CleanupService
{
    public function __construct(private AuditRepository $audits) {}

    #[Every('15m')]
    public function purgeExpiredAudits(): void
    {
        $this->audits->deleteExpired();
    }

    #[Every('00:00:00')]
    public function dailySummary(ScheduleRunContext $context): void
    {
        // Use the immutable run context for tracing or an idempotency key.
    }
}
```

Methods must be public, non-static, and explicitly return `void`. They may
accept no parameters or one `ScheduleRunContext`. Request-scoped providers,
controllers, middleware, and unregistered providers cannot own scheduled
methods. Build validates schedules and signatures before generating the
dispatch table:

```bash
vendor/bin/stride build
vendor/bin/stride schedule:work
```

The worker resolves the existing compiled provider instance; it does not
reflect over methods or build another container. Worker-scoped lazy providers
are constructed on their first scheduled invocation and then reused. FPM
requests do not start a scheduler.

## Schedule expressions

Intervals use ordered, unsigned integer components:

```text
{}w{}d{}h{}m{}s{}ms
```

At least one component is required. Components may occur once and in the order
shown. Examples: `1s`, `2w`, `1h2m` (62 minutes), `1d12h`, `1m30s`, and `500ms`.
Fractions, unknown units, out-of-order or repeated components, zero durations,
and integer overflow are compile errors. The worker starts an interval clock
after application boot and dependency resolution. Its first invocation is one
interval later. It uses a monotonic timer; ticks missed while a handler is
running are skipped rather than queued for catch-up.

Calendar schedules use exact fields and `*` wildcards:

```text
HH:MM:SS
Y/M/D
Y/M/D HH:MM:SS
```

Examples:

- `00:00:00`: once per day at midnight.
- `2:*:0`: at second zero of every minute from 02:00 through 02:59.
- `15:10:*`: every second during 15:10.
- `*/*/1`: every second on the first day of each month.
- `*/*/31`: every second on the 31st, only in months that have that day.
- `*/*/1 0:*:0`: every minute in the first hour of the first day of each month.

`*/1/*` has no step meaning and is rejected as an invalid date. Date-only
schedules omit the clock and therefore match every second on matching dates.
Calendar schedules run at whole-second resolution. Date and clock values are
validated during build; an impossible fixed date such as `2026/2/29` is
rejected. Worker startup does not replay the current matching second; matching
begins with the next observed wall-clock second.

Set the calendar timezone in `config/app.php`:

```php
'scheduler' => [
    'timezone' => 'Europe/Paris',
],
```

The default is `UTC`. Only named timezone identifiers are accepted, avoiding
ambiguous abbreviations. Calendar matching uses local wall time: a spring DST
gap has no matching instants, and a repeated fall-back time can run twice.

## Database-backed coordination, history and retries

The default `scheduler.persistence = 'local'` keeps the lightweight behavior:
one host-local file lock, no durable run history and no automatic retries. To
coordinate multiple schedule workers across hosts and persist attempts, install
`stride/db` (`composer require stride/db`) and bind the optional PDO store:

```php
use Stride\Attributes\Module;
use Stride\Db\Database;
use Stride\Db\PdoDatabase;
use Stride\Db\PdoScheduleStore;
use Stride\Scheduler\ScheduleStore;

#[Module(
    providers: [CleanupService::class, PdoDatabase::class, PdoScheduleStore::class],
    bindings: [
        Database::class => PdoDatabase::class,
        ScheduleStore::class => PdoScheduleStore::class,
    ],
)]
final class AppModule {}
```

Register the database CLI provider and configure the scheduler:

```php
'cli' => [
    'providers' => [\Stride\Db\Cli\DbCommandProvider::class],
],
'scheduler' => [
    'timezone' => 'UTC',
    'persistence' => 'database',
    'retries' => 3,                 // additional attempts; default 0
    'backoff' => [5, 30, 300],      // seconds; last value repeats
    'history_days' => 90,            // terminal history retention
],
```

Create the run table, then start the normal worker:

```bash
stride schedule:install
stride schedule:work
```

The PDO store supports MySQL, PostgreSQL and SQLite for history. MySQL and
PostgreSQL use per-schedule session advisory locks held for the entire handler;
the database releases the lock when the owning session closes. They coordinate
workers on different hosts without a fixed lease timeout. SQLite relies on the
existing same-host file lock and **does not provide cross-host coordination**.
Use MySQL or PostgreSQL when deploying more than one scheduler host. The
`scheduler.table` option changes the default `stride_schedule_runs` table name.

The table stores one row per scheduled occurrence: status, attempt count,
timestamps and the most recent handler error. Run IDs are stable for one
schedule ID and planned occurrence, and are reused for its retries.
`ScheduleRunContext::attempt` starts at 1 and increments on each attempt. A
handler can use the run ID as an idempotency key, but the
execution guarantee remains **at least once**, not exactly once: a process or
database connection can fail after the handler has performed its side effects
but before success is recorded. Make retried work idempotent and use normal
database transactions/uniqueness constraints for business effects.

The retry count is global and opt-in; it means extra attempts after the first
failure. Backoff values are seconds, and the final configured value is reused
for additional retries. An empty backoff list retries immediately. Exhausted
failures and successes remain in the history table and are pruned on worker
startup according to `history_days`; pending retries and interrupted runs are
not pruned. A killed worker's `running` record can be reclaimed after its
session lock is released, subject to the same retry limit. Only occurrences
observed by a running scheduler are recorded; missed calendar matches and
interval ticks are not replayed after downtime.

With database persistence, interval deadlines align to wall-clock interval
boundaries so replicas with synchronized clocks claim the same occurrence key.
Calendar schedules already use their configured timezone. Keep host clocks
synchronized (for example with NTP), and use the same schedule configuration
across replicas. Retry records are polled at up to one-second intervals by the
dedicated CLI worker; this does not add work to normal HTTP requests.

## Execution and safety boundaries

- One `schedule:work` process executes jobs serially. A job never overlaps
  itself within that process. A long handler delays other due handlers.
- A non-blocking file lock prevents a second worker for the same application
  root on the same host from starting. The optional MySQL/PostgreSQL store adds
  per-schedule session locks across hosts; SQLite remains host-local.
- Interval jobs use fixed-rate monotonic deadlines; after a handler completes,
  elapsed ticks are discarded. Calendar jobs also do not replay missed seconds.
- `ScheduleRunContext` provides the schedule ID, run ID, planned time, actual
  start time, timezone and attempt number. Local mode logs failures and
  continues without retry or persistent history; database mode records state
  and applies the configured retry policy.
- SIGINT/SIGTERM stop new ticks and allow the current synchronous handler to
  finish when `ext-pcntl` is available. PHP cannot safely interrupt arbitrary
  handler code or guarantee a grace period after forced termination.
- Database locks prevent concurrent execution for the same schedule while the
  lock-owning session remains alive. A lost connection can release the lock
  while application code is still running, so they do not guarantee exactly
  once execution. SQLite and local mode require one scheduler host.
- Developers must make retried or externally visible work idempotent and use
  database transactions, row locks or optimistic versions where concurrent
  application work can mutate the same data. A scheduler lock only coordinates
  the scheduled method; it does not serialize unrelated application writes.
- Rust's native HTTP worker does not host schedules. Zend/PHP callbacks must run
  on the calling thread, and the current native HTTP loop is synchronous. Calling
  scheduled PHP from that loop would block request handling; calling Zend from a
  separate Rust thread is unsafe. Keep `schedule:work` as a separate CLI process
  until the native runtime can host PHP work without compromising request
  latency or thread safety.

The scheduler has no effect on ordinary HTTP dispatch unless the application
explicitly calls its schedule-task accessor. There is no runtime reflection or
per-request schedule scan.
