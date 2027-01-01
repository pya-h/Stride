# Stride CPU parallel benchmark — 2027-01-01

Measured on PHP 8.4.28 (ZTS). PHP task workload: 16 tasks x 25000 sha256 rounds. Rust NativePool workload: 16 inputs x 262144 bytes sha256.

| Engine | Workload | Workers | Wall time | Speedup |
|---|---|---:|---:|---:|
| Sync (inline) | php-sha-loop | 1 | 281.1 ms | 1.00x |
| ProcessThreadPool | php-sha-loop | 2 | 158.9 ms | 1.77x |
| ProcessThreadPool | php-sha-loop | 4 | 133.5 ms | 2.11x |
| ProcessThreadPool | php-sha-loop | 8 | 123.3 ms | 2.28x |
| SwooleTaskPool | php-sha-loop | - | skipped: ext-swoole/openswoole unavailable | - |
| ParallelThreadPool | php-sha-loop | 2 | 157.4 ms | 1.79x |
| ParallelThreadPool | php-sha-loop | 4 | 159.8 ms | 1.76x |
| ParallelThreadPool | php-sha-loop | 8 | 120.8 ms | 2.33x |
| Rust NativePool | rust-sha-batch | - | skipped: stride extension unavailable | - |
