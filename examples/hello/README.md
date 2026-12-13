# Hello

The smallest complete Stride app: one module, one controller and four routes. No
providers, no middleware, no configuration beyond the module and PSR-4 path.

| Method | Path | Handler | Shows |
|---|---|---|---|
| GET | `/` | `index()` | a static route |
| GET | `/hello/{name}` | `hello(string $name)` | a route parameter bound by name |
| GET | `/square/{n:int}` | `square(int $n)` | a typed (`int`) route parameter |
| GET | `/greet?name=&times=` | `greet(string $name = 'world', int $times = 1)` | query parameters inferred from scalar handler parameters, with defaults |

## Run it

```bash
php bin/stride build --root examples/hello
php -S 127.0.0.1:8080 examples/hello/public/index.php
```

```bash
curl http://127.0.0.1:8080/
curl http://127.0.0.1:8080/hello/Stride
curl http://127.0.0.1:8080/square/7
curl "http://127.0.0.1:8080/greet?name=PHP&times=2"
```

A non-numeric `/square/{n}` value is a 404 because the route parameter is typed `int`.
A non-numeric `times` query value is a 422 from the generated validation.
