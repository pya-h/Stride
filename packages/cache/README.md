# stride/cache

Optional cache support for [Stride](../../README.md).

- PSR-16-style `Cache` contract: `get`, `set`, `delete`, `has`, `clear`.
- Adapters: `ArrayCache`, `FileCache`, `ApcuCache`, `RedisCache`.
- `CacheFactory` selects the adapter from `cache.driver` (`array`, `file`, `apcu`, `redis`).
- Zero cost for apps that do not reference this package.

## Install

```bash
composer require stride/cache
```

## Configure

```php
// config/app.php
return [
    'cache' => [
        'driver' => 'array',
    ],
];
```

Drivers: `array`, `file` (with `cache.directory`), `apcu`, `redis`
(with `cache.host` and `cache.port`).

## Wire

```php
use Stride\Attributes\Module;
use Stride\Cache\ArrayCache;
use Stride\Cache\Cache;

#[Module(
    providers: [ArrayCache::class],
    bindings: [Cache::class => ArrayCache::class]
)]
final class AppModule {}
```

Alternatively, `CacheFactory` reads `cache.*` config and returns the matching adapter.

## Adapters

- `ArrayCache`: in-memory, request/process lifetime.
- `FileCache`: atomic file writes under a directory.
- `ApcuCache`: requires `ext-apcu`.
- `RedisCache`: requires `ext-redis` (phpredis).

## Worker note

`ArrayCache` is per-worker. `ApcuCache` and `RedisCache` are shared.
