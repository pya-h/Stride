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

        $encoded = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        fwrite($this->stream, (is_string($encoded) ? $encoded : '{}') . "\n");
    }
}
