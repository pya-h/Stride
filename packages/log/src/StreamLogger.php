<?php

declare(strict_types=1);

namespace Stride\Log;

use Psr\Log\LoggerTrait;

final class StreamLogger implements Logger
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
            throw new \InvalidArgumentException('StreamLogger requires a stream resource.');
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
        $level = self::assertValidLevel($level);
        $line = sprintf("[%s] %s\n", $level, self::escapeNewlines(self::interpolate(self::stringifyMessage($message), $context)));
        fwrite($this->stream, $line);
    }
}
