<?php

declare(strict_types=1);

namespace Stride\Tests\Unit;

use Stride\Engine\Engines;
use Stride\Engine\NativeEngine;
use Stride\Engine\PhpEngine;

use function Stride\Tests\assertSame;
use function Stride\Tests\test;

test('the php engine is always available', function (): void {
    $engine = new PhpEngine();

    assertSame('php', $engine->name());
    assertSame(true, $engine->available());
    assertSame(PHP_VERSION, $engine->version());
});

test('auto selects the native engine only when the extension is loaded', function (): void {
    $choice = Engines::select('auto');

    assertSame('auto', $choice->requested);
    assertSame((new NativeEngine())->available() ? 'native' : 'php', $choice->engine->name());
    assertSame(null, $choice->fallbackReason);
});

test('an explicit native request falls back to php with a reason', function (): void {
    $choice = Engines::select('native');

    assertSame('native', $choice->requested);
    if ((new NativeEngine())->available()) {
        assertSame('native', $choice->engine->name());
        assertSame(null, $choice->fallbackReason);

        return;
    }
    assertSame('php', $choice->engine->name());
    assertSame('the native extension is not loaded', $choice->fallbackReason);
});

test('an explicit php request never uses the native engine', function (): void {
    $choice = Engines::select('php');

    assertSame('php', $choice->engine->name());
    assertSame(null, $choice->fallbackReason);
});

test('an unknown engine hint behaves like auto', function (): void {
    $choice = Engines::select('bogus');

    assertSame('auto', $choice->requested);
    assertSame(Engines::select('auto')->engine->name(), $choice->engine->name());
});
