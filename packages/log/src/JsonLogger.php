<?php

declare(strict_types=1);

namespace Stride\Log;

use Psr\Log\LoggerTrait;

final class JsonLogger implements Logger
{
    use LoggerTrait;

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
            'level' => (string) $level,
            'message' => (string) $message,
            'context' => $context,
        ];

        fwrite($this->stream, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }
}
