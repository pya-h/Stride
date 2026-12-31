<?php

declare(strict_types=1);

namespace Stride\Server;

use InvalidArgumentException;
use Stride\Config\Config;

final readonly class ServerOptions
{
    public const DEFAULT_HOST = '0.0.0.0';
    public const DEFAULT_PORT = 8080;
    public const DEFAULT_WORKERS = 1;
    public const DEFAULT_TASK_WORKERS = 0;
    public const DEFAULT_MAX_COROUTINES = 10_000;
    public const DEFAULT_MAX_REQUESTS = 0;
    public const DEFAULT_MAX_RSS_BYTES = 0;
    public const DEFAULT_MAX_HEADER_BYTES = 16_384;
    public const DEFAULT_MAX_HEADERS = 100;
    public const DEFAULT_MAX_BODY_BYTES = 1_048_576;
    public const DEFAULT_READ_TIMEOUT_MS = 30_000;
    public const DEFAULT_WRITE_TIMEOUT_MS = 30_000;

    public function __construct(
        public string $host = self::DEFAULT_HOST,
        public int $port = self::DEFAULT_PORT,
        public int $workers = self::DEFAULT_WORKERS,
        public int $taskWorkers = self::DEFAULT_TASK_WORKERS,
        public int $maxCoroutines = self::DEFAULT_MAX_COROUTINES,
        public int $maxRequests = self::DEFAULT_MAX_REQUESTS,
        public int $maxRssBytes = self::DEFAULT_MAX_RSS_BYTES,
        public int $maxHeaderBytes = self::DEFAULT_MAX_HEADER_BYTES,
        public int $maxHeaders = self::DEFAULT_MAX_HEADERS,
        public int $maxBodyBytes = self::DEFAULT_MAX_BODY_BYTES,
        public int $readTimeoutMs = self::DEFAULT_READ_TIMEOUT_MS,
        public int $writeTimeoutMs = self::DEFAULT_WRITE_TIMEOUT_MS,
    ) {
        if ($port < 0 || $port > 65535) {
            throw new InvalidArgumentException('Port must be between 0 and 65535.');
        }
        if ($workers < 1) {
            throw new InvalidArgumentException('Workers must be at least 1.');
        }
        if ($taskWorkers < 0) {
            throw new InvalidArgumentException('Task workers must be zero or greater.');
        }
        if ($maxCoroutines < 1) {
            throw new InvalidArgumentException('Max coroutines must be at least 1.');
        }
        if ($maxRequests < 0) {
            throw new InvalidArgumentException('Max requests must be zero or greater.');
        }
        if ($maxRssBytes < 0) {
            throw new InvalidArgumentException('Max RSS bytes must be zero or greater.');
        }
        if ($maxHeaderBytes < 1) {
            throw new InvalidArgumentException('Max header bytes must be at least 1.');
        }
        if ($maxHeaders < 1) {
            throw new InvalidArgumentException('Max headers must be at least 1.');
        }
        if ($maxBodyBytes < 0) {
            throw new InvalidArgumentException('Max body bytes must be zero or greater.');
        }
        if ($readTimeoutMs < 0) {
            throw new InvalidArgumentException('Read timeout must be zero or greater.');
        }
        if ($writeTimeoutMs < 0) {
            throw new InvalidArgumentException('Write timeout must be zero or greater.');
        }
    }

    public static function fromConfig(
        Config $config,
        string $host = self::DEFAULT_HOST,
        int $port = self::DEFAULT_PORT,
        int $workers = self::DEFAULT_WORKERS,
        ?int $taskWorkers = null,
        ?int $maxCoroutines = null,
        ?int $maxRequests = null,
        ?int $maxRssBytes = null,
    ): self {
        $int = static function (string $key, int $default) use ($config): int {
            $value = $config->get($key, $default);

            return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
        };

        $serverOrWorker = static function (string $field, int $default) use ($config, $int): int {
            if ($config->get('server.' . $field) !== null) {
                return $int('server.' . $field, $default);
            }

            return $int('worker.' . $field, $default);
        };

        return new self(
            host: $host,
            port: $port,
            workers: $workers,
            taskWorkers: $taskWorkers ?? $int('server.task_workers', $int('async.task_workers', self::DEFAULT_TASK_WORKERS)),
            maxCoroutines: $maxCoroutines ?? $int('server.max_coroutines', $int('async.max_coroutines', self::DEFAULT_MAX_COROUTINES)),
            maxRequests: $maxRequests ?? $serverOrWorker('max_requests', self::DEFAULT_MAX_REQUESTS),
            maxRssBytes: $maxRssBytes ?? $serverOrWorker('max_rss_bytes', self::DEFAULT_MAX_RSS_BYTES),
            maxHeaderBytes: $serverOrWorker('max_header_bytes', self::DEFAULT_MAX_HEADER_BYTES),
            maxHeaders: $serverOrWorker('max_headers', self::DEFAULT_MAX_HEADERS),
            maxBodyBytes: $int('http.max_body_bytes', self::DEFAULT_MAX_BODY_BYTES),
            readTimeoutMs: $serverOrWorker('read_timeout_ms', self::DEFAULT_READ_TIMEOUT_MS),
            writeTimeoutMs: $serverOrWorker('write_timeout_ms', self::DEFAULT_WRITE_TIMEOUT_MS),
        );
    }

    /** @return array<string, int> */
    public function toNativeOptions(): array
    {
        return [
            'max_header_bytes' => $this->maxHeaderBytes,
            'max_headers' => $this->maxHeaders,
            'max_body_bytes' => $this->maxBodyBytes > 0 ? $this->maxBodyBytes : PHP_INT_MAX,
            'max_requests' => $this->maxRequests,
            'max_rss_bytes' => $this->maxRssBytes,
            'read_timeout_ms' => $this->readTimeoutMs,
            'write_timeout_ms' => $this->writeTimeoutMs,
        ];
    }
}
