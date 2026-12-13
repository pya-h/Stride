<?php

declare(strict_types=1);

namespace Stride\Tests\Unit;

use InvalidArgumentException;
use Stride\Config\Config;

use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\test;

test('config reads dotted paths and typed values', function (): void {
    $config = new Config([
        'http' => ['max_body_bytes' => 1024, 'debug' => true],
        'name' => 'app',
        'ratio' => 1.5,
    ]);

    assertSame(1024, $config->get('http.max_body_bytes'));
    assertSame(1024, $config->int('http.max_body_bytes'));
    assertSame(true, $config->bool('http.debug'));
    assertSame('app', $config->string('name'));
    assertSame(1.5, $config->float('ratio'));
    assertSame('fallback', $config->get('missing', 'fallback'));
    assertSame(true, $config->has('http.debug'));
    assertSame(false, $config->has('http.missing'));
});

test('config typed getters reject missing and mistyped values', function (): void {
    $config = new Config(['value' => 'not-an-int']);

    assertThrows(InvalidArgumentException::class, static fn (): int => $config->int('missing'));
    assertThrows(InvalidArgumentException::class, static fn (): int => $config->int('value'));
    assertThrows(InvalidArgumentException::class, static fn (): string => $config->string('value2'));
});
