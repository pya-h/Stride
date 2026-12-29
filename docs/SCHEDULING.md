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

## Execution and safety boundaries

- One `schedule:work` process executes jobs serially. A job never overlaps
  itself within that process. A long handler delays other due handlers.
- A non-blocking file lock prevents a second worker for the same application
  root on the same host from starting. It is not a distributed lease and
  should not be relied on across hosts or shared filesystems.
- Interval jobs use fixed-rate monotonic deadlines; after a handler completes,
  elapsed ticks are discarded. Calendar jobs also do not replay missed seconds.
- `ScheduleRunContext` provides a stable schedule ID, unique run ID, planned
  time, actual start time and timezone. Failures are printed to STDERR and the
  worker continues; there is no automatic retry or persistent run history.
- SIGINT/SIGTERM stop new ticks and allow the current synchronous handler to
  finish when `ext-pcntl` is available. PHP cannot safely interrupt arbitrary
  handler code or guarantee a grace period after forced termination.
- Multiple replicas can run the same schedule simultaneously. Until a
  distributed lease backend is configured, enable the schedule worker on only
  one replica. Database-specific and external lock adapters remain future work.
- Developers must make retried or externally visible work idempotent and use
  database transactions, row locks or optimistic versions where concurrent
  application work can mutate the same data. The scheduler lock boundary (when
  added) will not serialize writes inside a handler.
- Rust's native HTTP worker does not host schedules. Scheduling is a separate
  CLI process by design, so FPM and HTTP worker counts cannot multiply timer
  instances. Native-loop integration is deferred until the runtime can safely
  host PHP callbacks and coordinate shutdown.

The scheduler has no effect on ordinary HTTP dispatch unless the application
explicitly calls its schedule-task accessor. There is no runtime reflection or
per-request schedule scan.
