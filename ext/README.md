# Native core (Rust)

The Rust side of Stride.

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
Debian/Kali), a C toolchain, and libclang for bindgen. On macOS also export
`RUSTFLAGS="-C link-arg=-undefined -C link-arg=dynamic_lookup"` so the Zend symbols
resolve from the PHP host binary at load time instead of failing the link. On machines with several LLVM
versions installed, point `LIBCLANG_PATH` (and `LLVM_CONFIG_PATH`) at one matching
installation: bindgen must parse the PHP headers with the builtin headers of the
libclang it loads, or it fails inside clang's own `xmmintrin.h`. CI pins LLVM 17
the same way.

## Loading the extension

Per process, nothing installed:

```bash
php -d extension=$PWD/ext/target/release/libstride_ext.so bin/stride check --root skeleton
php -d extension=$PWD/ext/target/release/libstride_ext.so tests/run.php
php -d extension=$PWD/ext/target/release/libstride_ext.so bench/engines.php
```

Installed system-wide from a CI prebuilt artifact (the `native` job uploads
`stride-<os>-php<version>` artifacts for Linux/macOS × PHP 8.3/8.4/8.5; pick the
one matching your PHP version exactly — extension binaries are bound to the PHP
API version and are not interchangeable):

```bash
cp libstride_ext.so "$(php-config --extension-dir)/stride.so"   # .dylib on macOS
printf 'extension=stride\n' | sudo tee "$(php-config --ini-dir)/99-stride.ini"
php -m | grep -i stride
php bin/stride doctor   # reports the loaded extension and selected engine
```

The module registers as `stride` (`extension_loaded('stride')`); `stride doctor` reports
whether it is loaded and which engine an artifact selects. With `engine: auto` the
compiled app uses the native router when the extension is loaded and the PHP router
otherwise; `--engine=php` forces the PHP engine. Worker mode with more than one
worker additionally needs `ext-pcntl`.

## Native worker runtime

`Stride\Rt\Server::run($handler, $host, $port, $options)` is the HTTP loop behind
`Application::serve()` and `stride serve`: it polls multiple keep-alive HTTP/1.1
sockets in Rust and returns when SIGTERM/SIGINT arrives. It decodes chunked
request bodies and writes streamed response bodies incrementally; the handler
receives the complete request body in its assoc request array (`method`,
`target`, `path`, `query_string`, `version`, `headers`, `body`, `remote_addr`)
and returns `[status, [[name, value], ...], body]`; a body may be a string or a
stream producer. PHP callbacks execute serially within each worker, preserving
Zend safety; socket multiplexing does not make arbitrary PHP handlers
concurrent. The runtime does not provide TLS, so terminate TLS at a trusted
reverse proxy. Duplicate request headers are joined with `, `.

Options include `max_requests` and `max_rss_bytes` (`0` = unlimited): reaching
either finishes the current response, closes keep-alive connections, and returns
so `NativeServerRuntime` can respawn the worker in its slot. More than one worker
requires `ext-pcntl`; worker-local singleton state is not shared across forks.

```bash
php -d extension=$PWD/ext/target/release/libstride_ext.so bin/stride serve --root skeleton --host 127.0.0.1 --port 8080 --workers 2
```

A PIE package is the planned distribution path for the extension.
