# Threads & Parallel Compute

Demonstrates Stride's compile-time validated `#[ParallelTask]` contract and
multi-engine `ThreadPool` architecture using transferable `readonly` DTOs.

| Method | Path | Description |
|---|---|---|
| GET | `/capabilities` | active pool capabilities and availability of all four execution engines |
| POST | `/hash-batch` | hashes submitted labels in parallel across worker processes via `HashWorkTask` |

## Standalone CLI demo (multi-core speedup)

Runs immediately on standard Linux/macOS NTS PHP with no third-party extensions:

```bash
php examples/threads/run.php
```

## Build, check and serve

```bash
php bin/stride build --root examples/threads
php bin/stride check --root examples/threads
php -S 127.0.0.1:8080 examples/threads/public/index.php
```

```bash
curl http://127.0.0.1:8080/capabilities
curl -X POST http://127.0.0.1:8080/hash-batch \
  -H 'content-type: application/json' \
  -d '{"labels":["alpha","beta","gamma","delta"],"rounds":2000}'
```

## Execution engines

| Engine | Works on NTS? | Requirement | Best for |
|---|---|---|---|
| `ProcessThreadPool` | Yes | `ext-pcntl` (Unix) | zero-dependency multi-core PHP compute |
| `SwooleTaskPool` | Yes | `ext-swoole` / `ext-openswoole` | offloading blocking PHP / SQLite off HTTP coroutines |
| `ParallelThreadPool` | **No (ZTS only)** | `ext-parallel` + ZTS PHP | true PHP OS threads with channel semantics |
| `Stride\Rt\NativePool` | Yes | compiled `stride` native ext | pure-Rust OS thread pool for CPU/hash batches |
