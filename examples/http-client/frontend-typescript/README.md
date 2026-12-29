# TypeScript browser HTTP-client example

From this example directory:

```bash
php ../../bin/stride http-client:generate --root . --openapi openapi.json \
  --target ts --mode fetch --out frontend-typescript/generated

tsc -p frontend-typescript/tsconfig.json
php -S 127.0.0.1:8080 -t . public/router.php
```

Open `http://127.0.0.1:8080/frontend-typescript/index.html`.

The generated `api.ts` module is build-time output; the browser loads compiled
JavaScript modules from `dist/` and does not parse OpenAPI. The PHP server must
be started from `examples/http-client`.
