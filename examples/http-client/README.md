# HTTP client example

This example demonstrates the three boundaries involved in API consumption:

1. **Stride backend:** `app/ExampleController.php` exposes `/api/users`.
2. **PHP service client:** generate a typed PHP client from the OpenAPI document for another PHP service.
3. **Browser frontend:** `frontend/index.html` and `frontend/app.js` call the backend with `fetch()`.

The package is optional. Generated PHP client code has no required PSR-18
runtime dependency; the application supplies transport/authentication behavior.
See [php-service-client/consumer.php](php-service-client/consumer.php) for a
complete PHP-to-PHP service call example.

## Backend

The example controller is compiled normally:

```bash
php ../../bin/stride build --root .
php -S 127.0.0.1:8080 -t . public/router.php
```

Open `http://127.0.0.1:8080/frontend/index.html`. The browser loads
`/api/users` and renders the JSON response. Stride's PHP HTTP client generator
is for PHP-to-PHP calls and is not used by browser JavaScript.

## Generate and use a PHP HTTP client

```bash
php ../../bin/stride http-client:generate --root . --openapi openapi.json \
  --target php \
  --namespace Example\\HttpClient\\Remote --out generated/http-client
```

## Generate TypeScript/JavaScript HTTP clients

```bash
php ../../bin/stride http-client:generate --root . --openapi openapi.json \
  --target ts --mode fetch --out generated/http-client-ts

php ../../bin/stride http-client:generate --root . --openapi openapi.json \
  --target ts --mode axios --out generated/http-client-ts
```

Fetch is the default TypeScript mode, so `--mode fetch` may be omitted.
`--mode` is valid only with `--target ts`; PHP remains the default target.
The emitted `api.ts` module contains DTOs, operation methods and an injectable
transport boundary. TypeScript builds are build-time code generation; the
browser does not parse the OpenAPI document at request time.

The application can then pass a transport closure and call the generated API:

```php
use Example\HttpClient\Remote\ApiClient;

$remote = new ApiClient(
    'http://127.0.0.1:8080',
    static fn (string $method, string $uri, array $headers, mixed $body): array =>
        remoteTransport($method, $uri, $headers, $body),
);

$response = $remote->listUsers();
```

The exact generated method names and transport result shape depend on the
OpenAPI operations and the installed generator version. Inspect
`generated/http-client/ApiClient.php` after generation rather than assuming a
method name in application code.

In a real PHP backend, the transport closure should apply service discovery,
authentication, timeout, retry policy and observability. Keep those concerns
outside generated DTO/client code.

The runnable [PHP-to-PHP consumer](php-service-client/README.md) loads the
generated `ApiClient`, injects a service bearer header in its transport
closure, calls `listUsers()`, and prints the result.

## Browser frontend

The plain JavaScript browser example uses a separate hand-written HTTP boundary:

```js
const response = await fetch('/api/users');
if (!response.ok) {
  throw new Error(`Backend returned ${response.status}`);
}
const payload = await response.json();
```

The runnable [TypeScript browser example](frontend-typescript/README.md)
generates and consumes the TypeScript fetch client instead:

```bash
php ../../bin/stride http-client:generate --root . --openapi openapi.json \
  --target ts --mode fetch --out frontend-typescript/generated
tsc -p frontend-typescript/tsconfig.json
php -S 127.0.0.1:8080 -t . public/router.php
```

Open `http://127.0.0.1:8080/frontend-typescript/index.html`. OpenAPI is processed
at build time; the browser loads compiled ES modules.
