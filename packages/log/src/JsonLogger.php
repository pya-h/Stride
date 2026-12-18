<?php

declare(strict_types=1);

namespace Stride\Log;

use Psr\Log\LoggerTrait;

final class JsonLogger implements Logger
{
    use LoggerTrait;
    use LogFormatting;

    /** @var resource */
    private $stream;

    /**
     * @param resource $stream
     */
    public function __construct($stream)
    {
        if (!is_resource($stream)) {
            throw new \InvalidArgumentException('JsonLogger requires a stream resource.');
        }

        $this->stream = $stream;
    }

    public static function open(string $target): self
    {
        $stream = fopen($target, 'a');
        if ($stream === false) {
            throw new \RuntimeException("Cannot open stream: {$target}");
        }

        return new self($stream);
    }

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $data = [
            'level' => self::assertValidLevel($level),
            'message' => self::interpolate(self::stringifyMessage($message), $context),
            'context' => self::sanitizeContext($context),
        ];

        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        $encoded = json_encode($data, $flags);
        if (!is_string($encoded)) {
            // The record itself is unencodable (for example nested too
            // deeply): emit a degraded, still-valid record instead of an
            // empty object that looks like a real log line.
            $encoded = json_encode([
                'level' => $data['level'],
                'message' => '[unencodable log record]',
                'context' => ['error' => json_last_error_msg()],
            ], $flags);
        }
        if (is_string($encoded)) {
            fwrite($this->stream, $encoded . "\n");
        }
    }
}
