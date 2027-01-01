# Streaming

Streaming responses, Server-Sent Events, streamed files and conditional GET in one small
app. Every route returns `Stride\Http\Response`, so no extra packages are needed.

| Method | Path | Handler | Shows |
|---|---|---|---|
| GET | `/stream/events` | `events()` | `Response::sse()` framing over a lazy generator |
| GET | `/stream/numbers` | `numbers()` | `Response::stream()` with any iterable of strings |
| GET | `/stream/report` | `report()` | `Response::streamFile()`: bounded memory, `Content-Length`, guessed type |
| GET | `/stream/cached` | `cached()` | `#[Cache(etag: true)]` conditional GET |

## Run it

```bash
php bin/stride build --root examples/streaming
php -S 127.0.0.1:8080 examples/streaming/public/index.php
```

`curl -N` disables curl's own buffering so SSE events print as they arrive:

```bash
curl -N http://127.0.0.1:8080/stream/events
curl http://127.0.0.1:8080/stream/numbers
curl -i http://127.0.0.1:8080/stream/report
```

## Conditional GET

```bash
ETAG=$(curl -sI http://127.0.0.1:8080/stream/cached | awk -F': ' 'tolower($1)=="etag"{print $2}' | tr -d '\r')
curl -i -H "If-None-Match: $ETAG" http://127.0.0.1:8080/stream/cached   # 304, no body
curl -I http://127.0.0.1:8080/stream/cached                            # HEAD: no body, GET length
```

`#[Cache(maxAge: 60, public: true, etag: true)]` emits `Cache-Control` plus a strong
sha256 `ETag`; a matching `If-None-Match` (exact, `W/` prefix, list or `*`) answers `304`
with the `ETag` kept and no body. Hashing costs about 0.4 µs per response, which is why it
is opt-in per route rather than automatic.

## Notes

- Chunks are produced lazily by `send()`; headers are final once the first chunk is out.
- `send()` drains active output buffers before the first chunk, so an `output_buffering`
  php.ini setting cannot batch the stream.
- The optional native worker writes streamed response chunks incrementally after
  headers are sent. Its Rust socket loop multiplexes connections, while each PHP
  handler remains serial within its worker; it does not provide TLS.
- `php bin/stride openapi --root examples/streaming` emits the OpenAPI document for these
  routes.
