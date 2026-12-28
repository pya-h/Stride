# Contract-first example

This example keeps an OpenAPI document and a hand-written Stride implementation
side by side.

```bash
php ../../bin/stride contract:verify --root . --openapi openapi.json
```

To generate initial scaffolds from the contract:

```bash
php ../../bin/stride contract:generate openapi.json --root . \
  --namespace Example\\ContractFirst\\Contract --out generated/Contract
```

The generated controller and DTOs are scaffolds: generated handlers are not
considered application implementations until their TODO bodies are replaced
and wired into the application module.
