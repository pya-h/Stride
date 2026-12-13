# Native core (Rust)

The Rust side of Stride. Design: `docs/MODEL.md` §13.

```text
Cargo.toml            workspace (edition 2024, toolchain pinned in rust-toolchain.toml)
crates/stride-core/   route table loader + matcher, parity-tested against the PHP router
```

`stride-core` parses the generated `routes.json` (schema 2) and matches requests with the
same semantics as the PHP router, including static-over-param precedence, backtracking
when a typed param fails, optional defaults, min/max and percent-decoding.

The shared fixtures in `../tests/Fixtures/native/` are consumed by both this crate
(`cargo test -p stride-core --test parity`) and the PHP suite
(`tests/Integration/NativeParityTest.php`), so a semantic drift fails on either side.

```bash
cd ext
cargo test
cargo fmt --all -- --check
cargo clippy --all-targets -- -D warnings
```

**Not built here:** the `stride-ext` PHP extension (`ext-php-rs`) needs `php-config`,
`phpize` and the PHP headers, which are not installed on every machine. Until they are,
the native engine stays unavailable and Stride runs on the PHP engine.
