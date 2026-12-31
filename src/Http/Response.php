<?php

declare(strict_types=1);

namespace Stride\Http;

use JsonException;

final class Response
{
    /** @var iterable<mixed>|null lazy chunks for streaming responses (validated when read); null for buffered */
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

        $response = new self($status);
        $response->headers = ['content-type' => 'application/json; charset=utf-8'];
        $response->body = $body;

        return $response;
    }

    public static function text(string $text, int $status = 200): self
    {
        $response = new self($status);
        $response->headers = ['content-type' => 'text/plain; charset=utf-8'];
        $response->body = $text;

        return $response;
    }

    public static function html(string $html, int $status = 200): self
    {
        $response = new self($status);
        $response->headers = ['content-type' => 'text/html; charset=utf-8'];
        $response->body = $html;

        return $response;
    }

    public static function empty(int $status = 204): self
    {
        return new self($status);
    }

    /**
     * Streaming response: chunks are produced lazily by `send()` (FPM/php -S)
     * instead of being buffered into `body`. The worker drains the stream into
     * its buffered reply (see Application::serve), so worker streaming is
     * buffered by construction until the native loop grows a chunk callback.
     *
     * @param iterable<string|\Stringable> $chunks
     * @param array<string, string> $headers
     */
    public static function stream(iterable $chunks, int $status = 200, array $headers = []): self
    {
        $response = new self($status, $headers);
        $response->stream = $chunks;

        return $response;
    }

    /**
     * Streams a file in bounded memory. The handler chooses the path and is
     * responsible for validating any user input that ends up in it; the
     * content type is guessed from the file when the extension is available.
     *
     * @param array<string, string> $headers
     */
    public static function streamFile(string $path, int $status = 200, array $headers = [], int $chunkSize = 8192): self
    {
        if (!is_file($path)) {
            throw new \InvalidArgumentException('streamFile path is not a file: ' . $path);
        }
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('streamFile chunk size must be at least 1.');
        }

        $names = array_map(static fn (int|string $name): string => strtolower((string) $name), array_keys($headers));
        if (!in_array('content-type', $names, true) && function_exists('mime_content_type')) {
            $type = mime_content_type($path);
            if (is_string($type) && $type !== '') {
                $headers['content-type'] = $type;
            }
        }
        if (!in_array('content-length', $names, true)) {
            $size = filesize($path);
            if ($size !== false) {
                $headers['content-length'] = (string) $size;
            }
        }

        return self::stream(self::fileChunks($path, $chunkSize), $status, $headers);
    }

    /**
     * Server-Sent Events framing over a stream. Each event is either a plain
     * string (data only) or an array with `data` plus optional `event`, `id`
     * and `retry` keys; multi-line data is split into one `data:` line each.
     *
     * @param iterable<string|array{data?: string, event?: string, id?: string, retry?: int}> $events
     * @param array<string, string> $headers
     */
    public static function sse(iterable $events, array $headers = []): self
    {
        $defaults = [
            'content-type' => 'text/event-stream; charset=utf-8',
            'cache-control' => 'no-cache',
            'x-accel-buffering' => 'no',
        ];
        $normalized = [];
        foreach ($headers as $name => $value) {
            $normalized[strtolower((string) $name)] = $value;
        }

        return self::stream(self::sseFrames($events), 200, array_merge($defaults, $normalized));
    }

    /**
     * The full body, materializing (and consuming) a stream if present.
     * Generators are single-use: a second call returns the buffered body.
     */
    public function bufferedBody(): string
    {
        if ($this->stream === null) {
            return $this->body;
        }

        $body = $this->body;
        foreach ($this->stream as $chunk) {
            $body .= self::chunkString($chunk);
        }
        $this->body = $body;
        $this->stream = null;

        return $body;
    }

    /** @return iterable<string> */
    private static function fileChunks(string $path, int $chunkSize): iterable
    {
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('streamFile chunk size must be at least 1.');
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new \RuntimeException('Cannot open stream file: ' . $path);
        }

        try {
            while (!feof($handle)) {
                $chunk = fread($handle, $chunkSize);
                if ($chunk === false) {
                    throw new \RuntimeException('Cannot read stream file: ' . $path);
                }
                if ($chunk !== '') {
                    yield $chunk;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param iterable<string|array<string, mixed>> $events
     * @return iterable<string>
     */
    private static function sseFrames(iterable $events): iterable
    {
        foreach ($events as $event) {
            if (is_string($event)) {
                $event = ['data' => $event];
            }
            if (!is_array($event)) {
                throw new \InvalidArgumentException('SSE events must be strings or arrays.');
            }

            $frame = '';
            foreach (['event', 'id'] as $field) {
                $value = $event[$field] ?? null;
                if ($value !== null) {
                    $value = (string) $value;
                    if (str_contains($value, "\r") || str_contains($value, "\n")) {
                        throw new \InvalidArgumentException("SSE {$field} must not contain CR or LF.");
                    }
                    $frame .= $field . ': ' . $value . "\n";
                }
            }
            if (isset($event['retry'])) {
                $frame .= 'retry: ' . (int) $event['retry'] . "\n";
            }

            $data = str_replace(["\r\n", "\r"], "\n", (string) ($event['data'] ?? ''));
            foreach (explode("\n", $data) as $line) {
                $frame .= 'data: ' . $line . "\n";
            }

            yield $frame . "\n";
        }
    }

    private static function chunkString(mixed $chunk): string
    {
        if (is_string($chunk)) {
            return $chunk;
        }
        if ($chunk instanceof \Stringable) {
            return (string) $chunk;
        }

        throw new \RuntimeException('Response stream chunks must be strings.');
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
            // With `output_buffering` enabled (4096 is common in php.ini) the
            // implicit buffer batches chunks regardless of flush(); a stream
            // owns the output, so drain the buffers before the first chunk.
            // A non-removable buffer cannot be drained: stop instead of looping.
            while (ob_get_level() > 0) {
                if (!@ob_end_flush()) {
                    @ob_flush();
                    break;
                }
            }

            foreach ($this->stream as $chunk) {
                // a vanished client ends the stream instead of being written to
                if (connection_aborted()) {
                    break;
                }
                echo self::chunkString($chunk);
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
