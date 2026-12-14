# Lifecycle

Request scope, the `RequestLifecycle` hook, request-scoped route middleware, global CORS
and route metadata in one app.

| Method | Path | Handler | Shows |
|---|---|---|---|
| GET | `/api/context` | `context()` | route middleware injecting the same scoped provider as the handler |
| GET | `/api/plain` | `plain()` | a scoped provider without route middleware |
| GET | `/v1/api/info` | `info()` | `#[Version('v1')]` path prefix |
| GET | `/api/legacy` | `legacy()` | `#[Deprecated]` response headers |
| OPTIONS | any known path | - | global CORS preflight |

## Run it

```bash
php bin/stride build --root examples/lifecycle
php -S 127.0.0.1:8080 examples/lifecycle/public/index.php
```

```bash
curl -i -H 'X-Request-Id: r1' http://127.0.0.1:8080/api/context
curl -i -H 'Origin: https://a.test' http://127.0.0.1:8080/missing        # 404, still CORS
curl -i -X OPTIONS -H 'Origin: https://a.test' -H 'Access-Control-Request-Method: GET' \
    http://127.0.0.1:8080/api/context
curl -i http://127.0.0.1:8080/v1/api/info
curl -i http://127.0.0.1:8080/api/legacy
```

## How the pieces fit

`Http/RequestContext` is `#[Provider(scope: 'request')]` and implements
`RequestLifecycle`. Its `onRequest(Request $request)` runs once, right after construction
and before anything else sees the instance, so it can read the `X-Request-Id` header
without depending on `Request` in its constructor.

`Http/AuditMiddleware` is route middleware (`#[Middleware]` on the handler) that takes
`RequestContext` in its constructor. The generated pipeline builds it inside the request
scope, so middleware and handler receive the *same* instance - compare the
`x-audit-serial` header with the `serial` field of the JSON body. A second request gets a
fresh instance (`serial` 2), and `/api/plain` has no audit headers because it declares no
middleware.

CORS is registered in `config/app.php` as **global** middleware. Global middleware wraps
routing, so it also decorates 404/405 replies, and it sees `OPTIONS` preflights before the
kernel's automatic `204 + Allow` answer. Route-level CORS would miss preflights.

`#[Version('v1')]` prefixes the route path (`/v1/api/info`); `#[Deprecated]` adds
`Deprecation: true` and a `Link: <...>; rel="deprecation"` header.
