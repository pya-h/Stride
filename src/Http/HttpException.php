<?php

declare(strict_types=1);

namespace Stride\Http;

use InvalidArgumentException;
use RuntimeException;

class HttpException extends RuntimeException
{
    /** @param array<string, string> $headers */
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly string $errorCode = 'http_error',
        public readonly array $headers = [],
    ) {
        if ($status < 100 || $status > 599) {
            throw new InvalidArgumentException('HTTP exception status must be between 100 and 599.');
        }
        foreach ($headers as $name => $value) {
            if (preg_match("/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/", (string) $name) !== 1 || str_contains($value, "\r") || str_contains($value, "\n")) {
                throw new InvalidArgumentException('Invalid HTTP exception header: ' . $name);
            }
        }

        parent::__construct($message, $status);
    }
}
