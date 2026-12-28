# Benchmarks

## Microbenchmarks (in-process)

```bash
php bench/run.php      # kernel/router micro-costs -> bench/results/kernel-*.md
php bench/engines.php  # PHP vs native router (extension required)
php bench/worker.php   # Stride worker loopback throughput (extension required)
```

## Real-HTTP benchmark (M5)

`bench/real.php` serves each fixture app over real HTTP (nginx + php-fpm by
default), verifies every endpoint, then measures with `wrk`
(warmup + 5 runs per scenario, medians reported).

```bash
# Full run (all apps/scenarios, defaults)
php bench/real.php

# Subset / quicker smoke runs
php bench/real.php --apps=stride,plain --scenarios=S0,S1,S2 --runs=3 --duration=2s
php bench/real.php --apps=stride --runtime=builtin --only-verify   # dev sanity check

# Knobs: --connections=50 --threads=4 --fpm-workers=8 --warmup=2s
#        --sweeps=3        # repeat the whole suite, rotated app order,
#                          # report median of sweep medians and their range
#        --out=bench/results/<date>-real --skip-install
```

A single sweep on a busy desktop machine is noisy. `--sweeps=N` repeats the
whole suite N times, rotating the app order each sweep. Reports use the median
of per-sweep medians, with the observed low–high sweep range and coefficient of
variation. This reduces sensitivity to one unusually high or low sweep; the
range is descriptive, not a confidence interval. Interference may move samples
in either direction.

```bash
# Recommended for publishable numbers on a shared machine
php bench/real.php --sweeps=3
```

Requirements: `wrk`, and for `--runtime=fpm` also `nginx` + `php-fpm8.4`
(Debian/Ubuntu packages `wrk nginx php8.4-fpm`). `--runtime=builtin` uses
`php -S` and is labelled a development sanity check, not production numbers.

### Fixture apps (`bench/apps/`)

Fixtures implement the same endpoint outcomes for S0–S6 (see `bench/real.php`
header), though S3's middleware implementation differs by framework. DB
scenarios use the same seeded SQLite file (`bench/seed-db.php`,
1,000 deterministic rows):

| App | What it is |
|---|---|
| `stride/` | Stride bench app: compiled via `stride build`, `stride/db` PDO routes |
| `plain/` | No framework: manual routing/validation/PDO in one file |
| `slim/` | Slim 4 minimal app (`composer install` on first run) |
| `symfony/` | Symfony 8.2 skeleton, attribute-routed controller, raw PDO |
| `laravel/` | Laravel 12 minimal app, production caches via `php artisan optimize`, raw PDO |

Outputs per run: `bench/results/<date>-real/summary.json`,
`bench/results/<date>-real/raw/*.txt` (raw wrk output) and
`bench/results/<date>-real-bench.md` (rendered from the JSON).

### Caveats

Single machine; governor/turbo recorded in the report, not pinned.
SQLite is a local file (framework + PDO cost), not a network database.
Stride worker mode is measured separately (`bench/results/worker-*.md`).

### Incremental build timing

The microbenchmarks above measure request/runtime cost and are not a build
compiler benchmark. Repeated local skeleton builds on the implementation
machine (PHP 8.4.28, 2026-12-29) measured an ordinary rebuild at roughly
45–60 ms wall time and an unchanged `--incremental` build at roughly 34–38 ms.
This is directional evidence for build-command overhead only, not a portable
compiler or large-project result. The persistent discovery cache affects
metadata scanning on builds that do not skip; there is no automated build
benchmark in `bench/run.php` yet.
