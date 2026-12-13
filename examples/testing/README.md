# Testing

A small quotes API plus a plain-PHP test suite that drives it through
`Stride\Testing\TestClient` - no PHPUnit, no Composer, no HTTP server.

The suite builds the app with `bin/stride build`, boots it once with
`Application::create()`, and dispatches requests in-process:

```bash
php examples/testing/tests/run.php
```

Expected tail:

```text
18 checks, 0 failures
```

## What the suite covers

| Check | Request |
|---|---|
| 200 and JSON body | `GET /quotes`, `GET /quotes/1` |
| 404 with an error code | `GET /quotes/999` |
| 201 and response-shape filtering | `POST /quotes` |
| 422 with per-field details | `POST /quotes` with invalid data |
| 204 and empty body | `DELETE /quotes/2` |
| `HEAD` keeps the status, drops the body | `HEAD /quotes` |
| `OPTIONS` returns 204 + `Allow` | `OPTIONS /quotes` |

## Files

```text
app/AppModule.php        module: QuoteController + QuoteService
app/QuoteService.php     in-memory repository with a seeded list
app/QuoteController.php  REST routes
app/CreateQuoteDto.php   validated request body
app/QuoteDto.php         response shape for POST
tests/run.php            the suite
```

`TestClient` also has `withHeader()`, `json()`, `put()`, `patch()` and `request()` when
you need more than the helpers used here.
