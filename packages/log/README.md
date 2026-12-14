# stride/log

Optional PSR-3 logging support for [Stride](../../README.md).

- Native contract: `Stride\Log\Logger` extends `Psr\Log\LoggerInterface`.
- Adapters: `ErrorLogLogger`, `StreamLogger`, `JsonLogger`.
- `LoggerFactory` selects the adapter from `log.driver` (`error_log`, `stream`, `json`).

## Install

```bash
composer require stride/log
```

## Configure

```php
// config/app.php
return [
    'log' => [
        'driver' => 'error_log',
    ],
];
```

Drivers: `error_log`, `stream` and `json` (with `log.stream`).

## Wire

```php
use Stride\Attributes\Module;
use Stride\Log\ErrorLogLogger;
use Stride\Log\Logger;

#[Module(
    providers: [ErrorLogLogger::class],
    bindings: [Logger::class => ErrorLogLogger::class]
)]
final class AppModule {}
```

Alternatively, `LoggerFactory` reads `log.*` config and returns the matching logger.

## Adapters

- `ErrorLogLogger`: writes to the PHP error log.
- `StreamLogger`: writes to a stream (file or `php://stdout`).
- `JsonLogger`: writes one JSON object per line to a stream.

## Worker note

Streams are opened lazily on first use. Reopening on `SIGHUP` is not required in v1.
