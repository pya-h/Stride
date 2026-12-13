<?php

declare(strict_types=1);

namespace Stride\Engine;

final class PhpEngine implements Engine
{
    public function name(): string
    {
        return 'php';
    }

    public function available(): bool
    {
        return true;
    }

    public function version(): ?string
    {
        return PHP_VERSION;
    }
}
