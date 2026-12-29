# Typed queue

This example uses `#[Job]` metadata compiled into `var/cache/stride/jobs.php`,
the existing Stride service graph for `handle()` dependencies, and the optional
PDO database queue driver.

## Run it

```bash
php bin/stride build --root examples/queue
php bin/stride queue:install --root examples/queue
php -S 127.0.0.1:8080 examples/queue/public/index.php
```

In another terminal:

```bash
curl -X POST http://127.0.0.1:8080/jobs/welcome/42
php bin/stride queue:work --root examples/queue --queue mail --once
```

The worker prints the queued welcome email. `queue:work` normally polls until it
receives a signal; `--once` handles at most one available message, and
`--max-jobs N` bounds a worker lifetime. Set `--lease N` longer than the
longest expected job runtime. An expired lease can cause another worker to
retry a job while the first worker is still running, so handlers must be
idempotent around external side effects.

## Payload contract

Jobs are final readonly classes with required, public readonly constructor-
promoted fields. Supported field types are scalar values, JSON-safe arrays,
backed enums, `DateTimeImmutable`, and recursively nested final readonly DTOs.
The compiler rejects unsupported types and unregistered or request-scoped
`handle()` dependencies. PHP does not express array element types natively, so
array contents are checked as JSON-safe values when dispatching.

Delivery is **at least once**, not exactly once. Failed handler calls are
retried up to `tries`; `backoff` values are seconds, with the final value reused
for additional attempts. Exhausted and malformed messages remain in the
database table with their last error for inspection. Use transactions/outbox
patterns for database updates paired with external side effects.
