# Stride CPU parallel benchmark — 2027-01-01

Measured on PHP 8.4.28 (NTS). PHP task workload: 16 tasks x 25000 sha256 rounds. Rust NativePool workload: 16 inputs x 262144 bytes sha256.

| Engine | Workload | Workers | Wall time | Speedup |
|---|---|---:|---:|---:|
| Sync (inline) | php-sha-loop | 1 | 279.3 ms | 1.00x |
| ProcessThreadPool | php-sha-loop | 2 | 152.0 ms | 1.84x |
| ProcessThreadPool | php-sha-loop | 4 | 96.6 ms | 2.89x |
| ProcessThreadPool | php-sha-loop | 8 | 90.8 ms | 3.08x |
| SwooleTaskPool | php-sha-loop | 2 | 199.8 ms | 1.40x |
| SwooleTaskPool | php-sha-loop | 4 | 144.2 ms | 1.94x |
| SwooleTaskPool | php-sha-loop | 8 | 93.1 ms | 3.00x |
| ParallelThreadPool | php-sha-loop | - | skipped: ZTS PHP + ext-parallel unavailable | - |
| PHP hash() sync | rust-sha-batch | 1 | 17.0 ms | 1.00x |
| Rust NativePool | rust-sha-batch | 2 | 16.1 ms | 1.06x |
| Rust NativePool | rust-sha-batch | 4 | 10.6 ms | 1.61x |
| Rust NativePool | rust-sha-batch | 8 | 8.3 ms | 2.06x |
