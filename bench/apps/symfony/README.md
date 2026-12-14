# Symfony bench fixture

Minimal Symfony 8.2 skeleton app implementing the shared M5 scenarios
(S0–S6) for `php bench/real.php`.

- Attribute-routed `BenchController`; DB access is raw PDO (the scenario
  isolates framework overhead; Doctrine is intentionally not used).
- The middleware scenario uses three `kernel.response` listeners (global)
  plus a route-level header set in the controller, because Symfony has no
  per-route middleware primitive.
- Run with `APP_ENV=prod APP_DEBUG=0`; clear the prod cache after changes.
  SQLite file at `var/bench.sqlite` (path overridable via `BENCH_DB`).
