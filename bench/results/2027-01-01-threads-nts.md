# Stride CPU parallel benchmark — 2027-01-01

Measured on PHP 8.4.28 (NTS). PHP task workload: 16 tasks x 25000 sha256 rounds. Rust NativePool workload: 16 inputs x 262144 bytes sha256.

| Engine | Workload | Workers | Wall time | Speedup |
|---|---|---:|---:|---:|
| Sync (inline) | php-sha-loop | 1 | 287.1 ms | 1.00x |
| ProcessThreadPool | php-sha-loop | 2 | 214.2 ms | 1.34x |
| ProcessThreadPool | php-sha-loop | 4 | 162.8 ms | 1.76x |
| ProcessThreadPool | php-sha-loop | 8 | 108.2 ms | 2.65x |
| SwooleTaskPool | php-sha-loop | 2 | 177.0 ms | 1.62x |
| SwooleTaskPool | php-sha-loop | 4 | 174.1 ms | 1.65x |
| SwooleTaskPool | php-sha-loop | 8 | 145.7 ms | 1.97x |
| ParallelThreadPool | php-sha-loop | - | skipped: ZTS PHP + ext-parallel unavailable | - |
| Rust NativePool | rust-sha-batch | - | skipped: stride extension unavailable | - |
