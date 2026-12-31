<?php

declare(strict_types=1);

namespace Stride\Async;

use RuntimeException;
use Throwable;

/**
 * Thrown when multiple concurrent tasks fail inside the same structured scope.
 */
final class AggregateAsyncException extends RuntimeException
{
    /**
     * @param array<int|string, Throwable> $exceptions
     */
    public function __construct(
        public readonly array $exceptions,
        string $message = '',
    ) {
        if ($message === '') {
            $count = count($exceptions);
            $first = reset($exceptions);
            $detail = $first instanceof Throwable ? $first->getMessage() : 'unknown error';
            $message = sprintf('%d concurrent tasks failed; first error: %s', $count, $detail);
        }

        parent::__construct($message, 0, $exceptions !== [] ? reset($exceptions) : null);
    }
}
