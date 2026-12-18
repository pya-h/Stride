<?php

declare(strict_types=1);

namespace Stride\Cache;

final class FileCache implements Cache
{
    private readonly string $directory;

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
        if (!is_file($file)) {
            return $default;
        }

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
        if (self::containsIncompleteClass($entry['value'])) {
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
        $temp = $file . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';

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
        $file = $this->file($key);
        if (!is_file($file)) {
            return false;
        }

        return unlink($file);
    }

    public function has(string $key): bool
    {
        $file = $this->file($key);
        if (!is_file($file)) {
            return false;
        }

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
        if (self::containsIncompleteClass($entry['value'])) {
            return false;
        }

        return true;
    }

    public function clear(): bool
    {
        $ok = true;
        foreach (new \DirectoryIterator($this->directory) as $item) {
            if ($item->isFile() && (str_ends_with($item->getFilename(), '.cache') || str_ends_with($item->getFilename(), '.tmp'))) {
                if (!@unlink($item->getPathname())) {
                    $ok = false;
                }
            }
        }

        return $ok;
    }

    private function file(string $key): string
    {
        return $this->directory . '/' . md5($key) . '.cache';
    }

    private static function containsIncompleteClass(mixed $value): bool
    {
        if ($value instanceof \__PHP_Incomplete_Class) {
            return true;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::containsIncompleteClass($item)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isStorable(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                if (!self::isStorable($item)) {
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
