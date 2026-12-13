<?php

declare(strict_types=1);

namespace Stride\Engine;

final class NativeEngine implements Engine
{
    public const EXTENSION = 'stride';

    public function name(): string
    {
        return 'native';
    }

    public function available(): bool
    {
        return extension_loaded(self::EXTENSION);
    }

    public function version(): ?string
    {
        $version = phpversion(self::EXTENSION);

        return $version === false ? null : $version;
    }
}
