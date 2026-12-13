<?php

declare(strict_types=1);

namespace Stride\Http;

use JsonException;

final class Response
{
    /** @var iterable<string>|null reserved for 1.x streaming; null for buffered responses */
    public ?iterable $stream = null;

    /** @param array<string, string> $headers */
    public function __construct(
        public int $status = 200,
        public array $headers = [],
        public string $body = '',
    ) {
        if ($status < 100 || $status > 599) {
            throw new \InvalidArgumentException('Response status must be between 100 and 599.');
        }

        $normalized = [];
        foreach ($headers as $name => $value) {
            self::assertSafeHeader((string) $name, $value);
            $normalized[strtolower((string) $name)] = $value;
        }
        $this->headers = $normalized;
    }

    public static function json(mixed $data, int $status = 200): self
    {
        try {
            $body = json_encode(
                $data,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException $error) {
            throw new \RuntimeException('Cannot encode response as JSON: ' . $error->getMessage(), 0, $error);
        }

        return new self($status, ['content-type' => 'application/json; charset=utf-8'], $body);
    }

    public static function text(string $text, int $status = 200): self
    {
        return new self($status, ['content-type' => 'text/plain; charset=utf-8'], $text);
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($status, ['content-type' => 'text/html; charset=utf-8'], $html);
    }

    public static function empty(int $status = 204): self
    {
        return new self($status);
    }

    public function withHeader(string $name, string $value): self
    {
        self::assertSafeHeader($name, $value);

        $clone = clone $this;
        $clone->headers[strtolower($name)] = $value;

        return $clone;
    }

    /** @param array<string, string> $headers */
    public function withHeaders(array $headers): self
    {
        $clone = $this;
        foreach ($headers as $name => $value) {
            $clone = $clone->withHeader((string) $name, $value);
        }

        return $clone;
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                header($name . ': ' . $value);
            }
        }

        if ($this->stream !== null) {
            foreach ($this->stream as $chunk) {
                echo $chunk;
                flush();
            }

            return;
        }

        echo $this->body;
    }

    private static function assertSafeHeader(string $name, string $value): void
    {
        if (preg_match("/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/", $name) !== 1) {
            throw new \InvalidArgumentException('Invalid response header name: ' . $name);
        }

        if (str_contains($value, "\r") || str_contains($value, "\n")) {
            throw new \InvalidArgumentException('Response header values must not contain CR or LF.');
        }
    }
}
