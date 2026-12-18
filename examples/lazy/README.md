# Lazy

`providers.auto_lazy` in a small app: an expensive provider is not constructed at boot,
only when a handler that needs it runs - and then once per worker process.

`config/app.php` enables it:

```php
'providers' => [
    'auto_lazy' => true,
],
```

| Method | Path | Handler | Shows |
|---|---|---|---|
| GET | `/reports/boot` | `StatusController::boot()` | the build counter without touching the provider |
| GET | `/reports/{name}` | `ReportController::show()` | first use constructs the provider |
| GET | `/reports/format/{name}` | `ReportController::format()` | interface default forwarded through the binding |

## Run it

```bash
php bin/stride build --root examples/lazy
php bin/stride graph --boot --root examples/lazy   # shows ReportController and SlowReportGenerator as lazy
php -S 127.0.0.1:8080 examples/lazy/public/index.php
```

```bash
curl http://127.0.0.1:8080/reports/boot        # {"builds":0}
curl http://127.0.0.1:8080/reports/boot        # {"builds":0} - still untouched
curl http://127.0.0.1:8080/reports/ada         # {"report":"report:ada","builds":1}
curl http://127.0.0.1:8080/reports/boot        # {"builds":1} - built once, shared after
```

## How it works

`SlowReportGenerator` stands in for a database or HTTP client and counts its own
constructions. `ReportController` depends on the `ReportGenerator` interface, which the
module binds to it; because the controller is handler-only, the compiler marks the
provider lazy instead of instantiating it while booting the app. `StatusController` has no
dependencies, so `/reports/boot` can observe the counter without causing a build.

For an eager consumer (global middleware, an exception handler) that must hold a lazy
provider, `providers.lazy_proxy` generates a forwarding interface proxy that constructs
the real provider on the first call - see `.stuff/MODEL.md` §9.3. Every consumer in this app
is lazy itself, so the proxy is not needed here.
