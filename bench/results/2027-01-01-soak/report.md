# Stride mixed soak — 2027-01-01

PHP 8.4.28, mysql, total 100000 requests, concurrency 32.

| Route | Requests |
|---|---:|
| health | 5000 |
| read | 15000 |
| write | 15000 |
| tx | 15000 |
| cache | 10000 |
| error | 5000 |
| sim | 25000 |
| context | 3000 |
| timeout | 4000 |
| sse | 3000 |

PSS ready 18881 KiB, warmed 25717 KiB, peak 29487 KiB, after 29447 KiB; peak growth limit after warmup: 4096 KiB.

PASS: no failures.
