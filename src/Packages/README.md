# Stride packages

Optional adapters that live outside the lean core types (`Stride\Http\Request` /
`Response`). They are part of this repository but only load when you ask for them.

## Cors

`Stride\Packages\Cors\CorsMiddleware` — CORS for actual and preflight requests.
Register it as a **global** middleware so preflight reaches it (the kernel
answers `OPTIONS` before route pipelines):

```php
// config/app.php
'middleware' => [
    \App\Http\RequestId::class,
    \Stride\Packages\Cors\CorsMiddleware::class,
],
```

Constructor options: `$allowedOrigins`, `$allowedMethods`, `$allowedHeaders`,
`$exposedHeaders`, `$allowCredentials`, `$maxAge` (see the class docblock).
As route middleware it still decorates actual requests.

## Psr7 / Psr15

`Stride\Packages\Psr7` converts between Stride types and PSR-7 messages and
adapts middleware/handlers in both directions. It needs a PSR-7 implementation;
this repository develops and tests against Guzzle PSR-7:

```bash
composer require guzzlehttp/psr7 ^3.0   # pulls psr/http-message, psr/http-factory
```

```php
use Stride\Packages\Psr7\Psr7Converter;
use Stride\Packages\Psr7\StrideHandler;

$psrRequest = Psr7Converter::toServerRequest($strideRequest);
$strideRequest = Psr7Converter::fromServerRequest($psrRequest);
$handler = new StrideHandler($app); // compiled app as a PSR-15 handler
```

Conversion notes: multi-value headers join with `, ` one way and are a flat
lower-case map the other; the PSR parsed body is ignored in favour of the raw
body stream; route params travel as the `params` attribute; streamed Stride
responses are materialized.
