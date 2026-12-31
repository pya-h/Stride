<?php

declare(strict_types=1);

use Stride\Cache\ApcuCache;
use Stride\Cache\ArrayCache;
use Stride\Cache\CacheFactory;
use Stride\Cache\FileCache;
use Stride\Config\Config;

use function Stride\Tests\assertFalse;
use function Stride\Tests\assertNull;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\assertTrue;
use function Stride\Tests\tempDirectory;
use function Stride\Tests\test;

test('cache: array adapter get/set/delete/has/clear', function (): void {
    $cache = new ArrayCache();
    assertNull($cache->get('missing'));
    assertFalse($cache->has('missing'));
    assertTrue($cache->set('k', 'v'));
    assertSame('v', $cache->get('k'));
    assertTrue($cache->has('k'));
    assertTrue($cache->delete('k'));
    assertFalse($cache->has('k'));
    assertFalse($cache->delete('k'));
    assertTrue($cache->set('k2', 1));
    assertSame(1, $cache->get('k2'));
    assertTrue($cache->clear());
    assertNull($cache->get('k2'));
});

test('cache: file adapter set/get/delete/has/clear', function (): void {
    $dir = tempDirectory('cache-file');
    $cache = new FileCache($dir);
    assertNull($cache->get('missing'));
    assertFalse($cache->has('missing'));
    assertTrue($cache->set('k', 'v'));
    assertSame('v', $cache->get('k'));
    assertTrue($cache->has('k'));
    assertTrue($cache->delete('k'));
    assertFalse($cache->has('k'));
    assertTrue($cache->set('k2', 1));
    assertSame(1, $cache->get('k2'));
    assertTrue($cache->clear());
    assertNull($cache->get('k2'));
});

test('cache: factory selects array driver', function (): void {
    $cache = CacheFactory::create(new Config(['cache' => ['driver' => 'array']]));
    assertTrue($cache instanceof ArrayCache);
});

test('cache: factory selects file driver', function (): void {
    $dir = tempDirectory('cache-file');
    $cache = CacheFactory::create(new Config(['cache' => ['driver' => 'file', 'directory' => $dir]]));
    assertTrue($cache instanceof FileCache);
});

test('cache: factory rejects unknown driver', function (): void {
    $err = assertThrows(\InvalidArgumentException::class, static function () {
        CacheFactory::create(new Config(['cache' => ['driver' => 'nope']]));
    });
    assertTrue(str_contains($err->getMessage(), 'Unknown cache driver'));
});

test('cache: core src has no references to optional cache package', function (): void {
    $root = dirname(__DIR__, 3);
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src'));
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $contents = (string) file_get_contents($file->getPathname());
        assertFalse(str_contains($contents, 'Stride\\Cache\\'), 'core src must not reference Stride\\Cache: ' . $file->getPathname());
    }
});

test('cache: ApcuCache requires ext-apcu', function (): void {
    if (extension_loaded('apcu')) {
        return;
    }

    $cache = new ApcuCache();
    $err = assertThrows(\RuntimeException::class, static function () use ($cache): void {
        $cache->get('k');
    });
    assertTrue(str_contains($err->getMessage(), 'apcu extension'));
});

test('cache: factory rejects apcu driver without ext-apcu', function (): void {
    if (extension_loaded('apcu')) {
        return;
    }

    $err = assertThrows(\RuntimeException::class, static function () {
        CacheFactory::create(new Config(['cache' => ['driver' => 'apcu']]));
    });
    assertTrue(str_contains($err->getMessage(), 'apcu extension'));
});

test('cache: factory rejects redis driver without ext-redis', function (): void {
    if (extension_loaded('redis')) {
        return;
    }

    $err = assertThrows(\RuntimeException::class, static function () {
        CacheFactory::create(new Config(['cache' => ['driver' => 'redis']]));
    });
    assertTrue(str_contains($err->getMessage(), 'redis extension'));
});

test('cache: array adapter expires zero-second TTL', function (): void {
    $cache = new ArrayCache();
    $cache->set('k', 'v', new DateInterval('PT0S'));
    assertFalse($cache->has('k'));
    assertNull($cache->get('k'));
});

test('cache: file adapter expires zero-second TTL', function (): void {
    $dir = tempDirectory('cache-file-ttl');
    $cache = new FileCache($dir);
    $cache->set('k', 'v', new DateInterval('PT0S'));
    assertFalse($cache->has('k'));
    assertNull($cache->get('k'));
});

test('cache: file adapter rejects objects instead of corrupting them', function (): void {
    $dir = tempDirectory('cache-file-object');
    $cache = new FileCache($dir);
    assertFalse($cache->set('object', new stdClass()));
    assertFalse($cache->set('nested', ['a' => [new stdClass()]]));
    assertNull($cache->get('object'));
    assertTrue($cache->set('list', ['a' => [1, 2]]));
    assertSame(['a' => [1, 2]], $cache->get('list'));
});

test('cache: file adapter returns default for legacy object payloads', function (): void {
    $dir = tempDirectory('cache-file-legacy');
    $cache = new FileCache($dir);
    $legacy = $dir . '/' . md5('legacy') . '.cache';
    file_put_contents($legacy, serialize(['value' => new stdClass(), 'expires' => null]));
    assertSame('fallback', $cache->get('legacy', 'fallback'));
    assertFalse($cache->has('legacy'), 'legacy object payload must not count as a hit');
});

test('cache: file adapter removes existing values on non-positive TTL', function (): void {
    $dir = tempDirectory('cache-file-negative-ttl');
    $cache = new FileCache($dir);
    assertTrue($cache->set('k', 'v'));
    assertSame('v', $cache->get('k'));

    assertTrue($cache->set('k', 'new', -1));
    assertFalse($cache->has('k'));
    assertNull($cache->get('k'));
});

test('file adapter self-heals corrupt cache files', function (): void {
    $dir = tempDirectory('cache-file-corrupt');
    $cache = new FileCache($dir);
    $file = $dir . '/' . md5('k') . '.cache';
    file_put_contents($file, 'not a serialized payload');
    assertSame('fallback', $cache->get('k', 'fallback'));
    assertFalse(is_file($file), 'the corrupt entry must be removed');
    assertFalse($cache->has('k'));
});

test('file adapter removes existing values on non-positive TTL even for unstoreable values', function (): void {
    $dir = tempDirectory('cache-file-negative-ttl-object');
    $cache = new FileCache($dir);
    assertTrue($cache->set('k', 'v'));
    assertSame('v', $cache->get('k'));
    assertTrue($cache->set('k', new stdClass(), -1));
    assertFalse($cache->has('k'));
    assertNull($cache->get('k'));
});

test('cache: array adapter removes existing entry on negative TTL', function (): void {
    $cache = new ArrayCache();
    $cache->set('k', 'v');
    $cache->set('k', 'expired', -1);
    assertFalse($cache->has('k'));
    assertNull($cache->get('k'));
});

test('cache: file adapter clear skips fresh tmp files and removes stale tmp files', function (): void {
    $dir = tempDirectory('cache-file-clear-tmp');
    $cache = new FileCache($dir);
    $cache->set('k', 'v');
    $freshTmp = $dir . '/fresh.tmp';
    $staleTmp = $dir . '/stale.tmp';
    file_put_contents($freshTmp, 'wip');
    file_put_contents($staleTmp, 'old');
    touch($staleTmp, time() - 120);

    assertTrue($cache->clear());
    assertFalse($cache->has('k'));
    assertTrue(is_file($freshTmp), 'fresh .tmp file must be preserved during clear()');
    assertFalse(is_file($staleTmp), 'stale .tmp file must be removed during clear()');
});
