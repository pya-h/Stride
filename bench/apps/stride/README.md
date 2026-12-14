# Stride bench fixture

Minimal Stride app implementing the shared M5 scenarios (S0–S6) for
`php bench/real.php`. SQLite file at `var/bench.sqlite`, seeded by
`php bench/seed-db.php`.

Routed by `public/index.php` (FPM/`php -S`) or `server.php` (native worker).
