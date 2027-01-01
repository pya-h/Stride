# Extensionless Fiber runtime

This small app demonstrates the optional `stride/async-fiber` server without
database or cache dependencies. It uses Stride's ordinary direct-style handler
syntax and cooperative `Async` APIs; the simulated waits are timers, not network
clients. Replace them with Amp-compatible I/O for real services.

| Method | Path | Description |
|---|---|---|
| GET | `/runtime` | Reports whether the Fiber runtime is active and shows the request context. |
| GET | `/fanout` | Concurrent timer-based `Async::all()` and bounded `Async::map()` under a timeout. |

## Install and run

From the repository root, install this example's optional dependencies:

```bash
cd examples/fiber
composer install
cd ../..
php bin/stride build --root examples/fiber
php bin/stride check --root examples/fiber
php -d auto_prepend_file=examples/fiber/vendor/autoload.php \
  bin/stride serve --root examples/fiber --runtime=fiber
```

The Fiber runtime supports one worker and no task workers. For concurrent
requests to `/fanout`, run the Stride server with the Fiber runtime; PHP's
built-in server uses the synchronous runtime and executes the same work
sequentially.

```bash
curl http://127.0.0.1:8080/runtime
curl http://127.0.0.1:8080/fanout
```

`/fanout` returns elapsed time for the three independent timer waits and the
results of a four-item map limited to two concurrent tasks. The sync fallback
produces the same response shape and results, but takes the waits sequentially.

To exercise the synchronous fallback explicitly:

```bash
php -S 127.0.0.1:8080 examples/fiber/public/index.php
```

Install optional Amp SQL/Redis clients and use Stride's automatic adapter
factories only when you want to demonstrate database or cache I/O; those
adapters and their narrower DSN/options support are documented in
[`packages/async-fiber`](../../packages/async-fiber/README.md).
