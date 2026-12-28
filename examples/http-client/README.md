# HTTP client example

This example demonstrates generating a typed PHP client from Stride's OpenAPI
output.

```bash
php ../../bin/stride build --root .
php ../../bin/stride openapi --root . --output openapi.json
php ../../bin/stride http-client:generate --root . --openapi openapi.json \
  --namespace Example\\HttpClient\\Remote --out generated/http-client
```

The package is optional and generated code has no required PSR-18 runtime
dependency. Pass a closure to the generated client constructor to provide
transport/authentication behavior.
