<?php

declare(strict_types=1);

namespace Stride\Cache;

final class FileCache implements Cache
{
    private const MAX_DEPTH = 64;

    private const STALE_TEMP_TTL_SECONDS = 60;

    private readonly string $directory;

    private static int $tempSequence = 0;

    public function __construct(string $directory)
    {
        $this->directory = $directory;
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException("Cannot create cache directory: {$directory}");
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $file = $this->file($key);
        $data = @file_get_contents($file);
        if ($data === false) {
            return $default;
        }

        $entry = @unserialize($data, ['allowed_classes' => false]);
        if (!is_array($entry) || !array_key_exists('value', $entry) || !array_key_exists('expires', $entry)) {
            // Corrupt or legacy payload: drop the file so the warning does
            // not repeat on every read.
            @unlink($file);

            return $default;
        }
        if ($entry['expires'] !== null && $entry['expires'] <= time()) {
            @unlink($file);

            return $default;
        }
        if ((str_contains($data, 'O:') || str_contains($data, 'C:')) && self::containsIncompleteClass($entry['value'])) {
            @unlink($file);

            return $default;
        }

        return $entry['value'];
    }

    public function set(string $key, mixed $value, null|int|\DateInterval $ttl = null): bool
    {
        $expires = self::expiration($ttl);
        if ($expires !== null && $expires <= time()) {
            // A zero/negative TTL means "already expired": store nothing and
            // remove any previous value (consistent with Array/Redis caches).
            @unlink($this->file($key));

            return true;
        }

        // Entries are read back with allowed_classes=false (a cache file must
        // not become an object-injection vector), so objects/resources can
        // never round-trip. Reject them instead of storing corrupt data.
        if (!self::isStorable($value)) {
            return false;
        }

        $data = serialize([
            'value' => $value,
            'expires' => $expires,
        ]);
        $file = $this->file($key);
        $temp = $file . '.' . (getmypid() ?: 0) . '.' . (++self::$tempSequence) . '.tmp';

        if (file_put_contents($temp, $data) !== strlen($data)) {
            @unlink($temp);

            return false;
        }
        if (!rename($temp, $file)) {
            @unlink($temp);

            return false;
        }

        return true;
    }

    public function delete(string $key): bool
    {
        return @unlink($this->file($key));
    }

    public function has(string $key): bool
    {
        $file = $this->file($key);
        $data = @file_get_contents($file);
        if ($data === false) {
            return false;
        }

        $entry = @unserialize($data, ['allowed_classes' => false]);
        if (!is_array($entry) || !array_key_exists('value', $entry) || !array_key_exists('expires', $entry)) {
            @unlink($file);

            return false;
        }
        if ($entry['expires'] !== null && $entry['expires'] <= time()) {
            @unlink($file);

            return false;
        }
        if ((str_contains($data, 'O:') || str_contains($data, 'C:')) && self::containsIncompleteClass($entry['value'])) {
            @unlink($file);

            return false;
        }

        return true;
    }

    public function clear(): bool
    {
        $ok = true;
        $staleBefore = time() - self::STALE_TEMP_TTL_SECONDS;
        foreach (new \DirectoryIterator($this->directory) as $item) {
            if (!$item->isFile()) {
                continue;
            }
            $name = $item->getFilename();
            $isCache = str_ends_with($name, '.cache');
            $isStaleTemp = str_ends_with($name, '.tmp') && $item->getMTime() < $staleBefore;
            if (!$isCache && !$isStaleTemp) {
                continue;
            }
            $path = $item->getPathname();
            if (!@unlink($path) && is_file($path)) {
                $ok = false;
            }
        }

        return $ok;
    }

    private function file(string $key): string
    {
        return $this->directory . '/' . md5($key) . '.cache';
    }

    private static function containsIncompleteClass(mixed $value, int $depth = 0): bool
    {
        if ($depth > self::MAX_DEPTH) {
            return false;
        }
        if ($value instanceof \__PHP_Incomplete_Class) {
            return true;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::containsIncompleteClass($item, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isStorable(mixed $value, int $depth = 0): bool
    {
        if ($depth > self::MAX_DEPTH) {
            return false;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (!self::isStorable($item, $depth + 1)) {
                    return false;
                }
            }

            return true;
        }

        return !is_object($value) && !is_resource($value);
    }

    private static function expiration(null|int|\DateInterval $ttl): ?int
    {
        if ($ttl === null) {
            return null;
        }

        if ($ttl instanceof \DateInterval) {
            return (new \DateTimeImmutable())->add($ttl)->getTimestamp();
        }

        if ($ttl > PHP_INT_MAX - time()) {
            // time() + $ttl would overflow to float; clamp to the largest
            // possible timestamp (the entry then never expires).
            return PHP_INT_MAX;
        }

        return time() + $ttl;
    }
}
