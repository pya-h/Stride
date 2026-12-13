<?php

declare(strict_types=1);

namespace Stride\Validation;

use RuntimeException;

final class ValidationException extends RuntimeException
{
    /** @param array<string, list<string>> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct('The given data was invalid.', 422);
    }
}
