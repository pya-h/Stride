# Env

The `stride env:gen` command turns a `.env` file into typed static accessors at
`config/env.php`. The framework reads no reflection and parses no env file at request time
for these values: the values are emitted as PHP literals, so reading one is a method call
returning a constant.

`.env`:

```dotenv
APP__NAME=Stride Env Example
APP__DEBUG=true
INT_HTTP_PORT=8080
HTTP__MAX_BODY_BYTES=65536
FLOAT_RATE=0.15
DATE_LAUNCHED=2026-01-02
BOOL_FEATURE_PREVIEW=true
DATABASE__HOST=localhost
DATABASE__PORT=5432
DATABASE__NAME=stride
```

`stride env:gen` generates `config/env.php` in the configured `Example\Env\` namespace:

- `__` adds a nesting level: `DATABASE__HOST` becomes `Env::database()->host()`.
- Snake case becomes camelCase: `HTTP__MAX_BODY_BYTES` becomes `Env::http()->maxBodyBytes()`.
- The first segment can force a type with `INT_`, `FLOAT_`, `BOOL_` or `DATE_` (stripped from
  the name). Otherwise integers, floats, booleans and dates are inferred, and everything
  else is a string (`DATABASE__PORT` is automatically `int`, `DATE_LAUNCHED` is
  `\DateTimeImmutable`).

`config/app.php` requires the generated file and uses its accessors to build framework
config, so `'debug'` and `'http.max_body_bytes'` come from the same typed source:

```php
require_once __DIR__ . '/env.php';

use Example\Env\Env;

return [
    'debug' => Env::app()->debug(),
    'http' => ['max_body_bytes' => Env::http()->maxBodyBytes()],
    // ...
];
```

`EnvController` reads the generated accessors directly and also reads the resulting
`Config` values through DI.

| Method | Path | Description |
|---|---|---|
| GET | `/env` | Typed env values plus the config values derived from them |
| GET | `/env/types` | The PHP type returned by each accessor |

## Generate and check

The generated file is committed like any other source file, and `--check` is a CI
freshness gate:

```bash
php bin/stride env:gen --root examples/env
php bin/stride env:gen --root examples/env --check
php bin/stride build --root examples/env
```

If you edit `.env`, rerun `env:gen` before building or serving. The generated header marks
the file as generated; do not edit `config/env.php` by hand. To print the generated code
instead of writing it, use `--out -`; for a nested PHP array instead of classes, use
`--array`.

## Run it

```bash
php bin/stride build --root examples/env
php -S 127.0.0.1:8080 examples/env/public/index.php
```

```bash
curl http://127.0.0.1:8080/env
curl http://127.0.0.1:8080/env/types
```

With Composer installed in the example, `config/env.php` is registered in
`composer.json` under `autoload.classmap` (run `composer dump-autoload` after changing
the class names); without Composer, `config/app.php` requires the generated file
directly.
