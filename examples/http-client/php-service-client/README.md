# PHP-to-PHP service client

This sub-example consumes the HTTP client example from another PHP process.
It demonstrates the boundary described in the parent example: PHP backend to
PHP service, with the transport and authentication policy supplied by the
application.

First start the Stride backend and generate the client:

```bash
cd examples/http-client
php ../../bin/stride serve --root . --host 127.0.0.1 --port 8080

# in another shell
php ../../bin/stride http-client:generate --root . --openapi openapi.json \
  --namespace Example\\HttpClient\\Remote --out generated/http-client
```

Then run the consumer:

```bash
php examples/http-client/php-service-client/consumer.php
```

The script loads the generated `ApiClient`, adds an application-level bearer
header, and uses PHP's HTTP stream wrapper. In production, replace that
transport closure with the project's HTTP stack, circuit breaker, retries,
timeouts and observability instrumentation.
