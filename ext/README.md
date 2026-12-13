# Native core (Rust)

The Rust side of Stride. Design: `docs/MODEL.md` §13.

```text
Cargo.toml            workspace (edition 2024, toolchain pinned in rust-toolchain.toml)
crates/stride-core/   route table loader + matcher, parity-tested against the PHP router
crates/stride-http/   HTTP/1.1 request head parsing and framing for the worker (M3)
crates/stride-ext/    ext-php-rs binding: Stride\Rt\Router instances (load/match/allowed/version)
```

`stride-core` parses the generated `routes.json` (schema 2) and matches requests with the
same semantics as the PHP router, including static-over-param precedence, backtracking
when a typed param fails, optional defaults, min/max and percent-decoding.

The shared fixtures in `../tests/Fixtures/native/` are consumed by both this crate
(`cargo test -p stride-core --test parity`) and the PHP suite
(`tests/Integration/NativeParityTest.php`), so a semantic drift fails on either side.

## Build and test

```bash
cd ext
cargo test
cargo fmt --all -- --check
cargo clippy --all-targets -- -D warnings
cargo build --release -p stride-ext
```

Building `stride-ext` needs `php-config`, `phpize` and the PHP headers (`php8.4-dev` on
Debian/Kali), a C toolchain, and libclang for bindgen. On machines with several LLVM
versions installed, point `LIBCLANG_PATH` (and `LLVM_CONFIG_PATH`) at one matching
installation: bindgen must parse the PHP headers with the builtin headers of the
libclang it loads, or it fails inside clang's own `xmmintrin.h`. CI pins LLVM 17
the same way.

## Loading the extension

The extension is loaded per process; nothing is installed system-wide:

```bash
php -d extension=$PWD/ext/target/release/libstride_ext.so bin/stride check --root skeleton
php -d extension=$PWD/ext/target/release/libstride_ext.so tests/run.php
php -d extension=$PWD/ext/target/release/libstride_ext.so bench/engines.php
```

The module registers as `stride` (`extension_loaded('stride')`); `stride doctor` reports
whether it is loaded and which engine an artifact selects. With `engine: auto` the
compiled app uses the native router when the extension is loaded and the PHP router
otherwise; `--engine=php` forces the PHP engine.

A PIE package is the planned distribution path once the extension is stable.
