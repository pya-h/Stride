<?php

declare(strict_types=1);

namespace Stride\Db;

final class QueryException extends DatabaseException
{
    /** @param array<int|string, mixed> $params */
    public function __construct(string $message, public readonly string $sql, public readonly array $params = [], ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
