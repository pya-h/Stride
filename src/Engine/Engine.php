<?php

declare(strict_types=1);

namespace Stride\Engine;

interface Engine
{
    /** 'php' or 'native'. */
    public function name(): string;

    public function available(): bool;

    public function version(): ?string;
}
