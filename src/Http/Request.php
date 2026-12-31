<?php

declare(strict_types=1);

namespace Stride\Http;

use JsonException;

final class Request
{
    private bool $jsonDecoded = false;
    private mixed $jsonValue = null;

    /**
     * @param array<array-key, mixed> $query
     * @param array<array-key, string> $headers
     * @param array<string, string|null> $params
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public array $headers = [],
        public string $body = '',
        public array $params = [],
        public string $remoteIp = '',
        bool $headersNormalized = false,
    ) {
        $this->method = strtoupper($method);

        if ($headersNormalized) {
            $this->headers = $headers;
        } else {
            $normalized = [];
            foreach ($headers as $name => $value) {
                $normalized[strtolower((string) $name)] = is_scalar($value) ? (string) $value : '';
            }
            $this->headers = $normalized;
        }
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = (string) $value;
            }
        }

        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        }
        if (isset($_SERVER['CONTENT_LENGTH'])) {
            $headers['content-length'] = (string) $_SERVER['CONTENT_LENGTH'];
        }

        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
        $path = parse_url($uri, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            $path = '/';
        }

        return new self(
            method: (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'),
            path: $path,
            query: $_GET,
            headers: $headers,
            body: (string) file_get_contents('php://input'),
            remoteIp: (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            headersNormalized: true,
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function json(): mixed
    {
        if ($this->jsonDecoded) {
            return $this->jsonValue;
        }

        if ($this->body === '') {
            $this->jsonDecoded = true;

            return $this->jsonValue = null;
        }

        try {
            $decoded = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new HttpException(400, 'Invalid JSON body.', 'invalid_json');
        }

        $this->jsonDecoded = true;

        return $this->jsonValue = $decoded;
    }
}
