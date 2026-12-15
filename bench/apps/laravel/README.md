# Laravel 12 bench fixture

Minimal Laravel 12 app implementing the shared M5 scenarios (S0–S6) for
`php bench/real.php`. Run `composer install` in this directory first (the
harness does it when `vendor/` is missing), then the harness runs
`php artisan optimize` (config/route/event/view caches) before serving, which
is the production-style setup for this framework.

Three global middleware plus one route middleware add the `x-bench-mw-1..4`
headers. Database access is raw PDO (no Eloquent) so the scenario isolates
framework overhead. SQLite file at `var/bench.sqlite` (path overridable via
`BENCH_DB`).
