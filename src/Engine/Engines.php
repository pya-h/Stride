<?php

declare(strict_types=1);

namespace Stride\Engine;

final class Engines
{
    public const HINTS = ['php', 'auto', 'native'];

    public static function select(string $hint): EngineChoice
    {
        $requested = in_array($hint, self::HINTS, true) ? $hint : 'auto';
        if ($requested === 'php') {
            return new EngineChoice(new PhpEngine(), $requested);
        }

        $native = new NativeEngine();
        if ($native->available()) {
            return new EngineChoice($native, $requested);
        }

        return new EngineChoice(
            new PhpEngine(),
            $requested,
            $requested === 'native' ? 'the native extension is not loaded' : null,
        );
    }
}
