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
#                          # report the best sweep median per scenario
#        --out=bench/results/<date>-real --skip-install
```

A single sweep on a busy desktop machine is noisy. `--sweeps=N` repeats the
whole suite N times, rotating the app order each sweep so transient background
load is spread across frameworks instead of always hitting the first one. The
report then shows the best sweep median per app/scenario plus a cross-sweep
spread table, so disagreement between sweeps is visible instead of hidden.

```bash
# Recommended for publishable numbers on a shared machine
php bench/real.php --sweeps=3
```

Requirements: `wrk`, and for `--runtime=fpm` also `nginx` + `php-fpm8.4`
(Debian/Ubuntu packages `wrk nginx php8.4-fpm`). `--runtime=builtin` uses
`php -S` and is labelled a development sanity check, not production numbers.

### Fixture apps (`bench/apps/`)

All fixtures implement identical S0–S6 semantics (see `bench/real.php`
header) against the same seeded SQLite file (`bench/seed-db.php`,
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
