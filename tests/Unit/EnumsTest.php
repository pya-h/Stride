<?php

declare(strict_types=1);

namespace Stride\Tests\Unit;

use function Stride\Tests\assertNull;
use function Stride\Tests\assertSame;
use function Stride\Tests\test;

use Stride\Validation\Enums;

enum IntBackedProbe: int
{
    case One = 1;
    case Hundred = 100;
}

enum StringBackedProbe: string
{
    case One = '1';
    case Active = 'active';
}

test('enums::from accepts only plain integers for int-backed enums', function (): void {
    assertSame(IntBackedProbe::One, Enums::from('1', IntBackedProbe::class));
    assertSame(IntBackedProbe::One, Enums::from(1, IntBackedProbe::class));
    assertNull(Enums::from('1.5', IntBackedProbe::class));
    assertNull(Enums::from('1e2', IntBackedProbe::class));
    assertNull(Enums::from('99999999999999999999', IntBackedProbe::class));
});

test('enums::from accepts only strings for string-backed enums', function (): void {
    assertSame(StringBackedProbe::One, Enums::from('1', StringBackedProbe::class));
    assertNull(Enums::from(1, StringBackedProbe::class));
    assertSame(StringBackedProbe::Active, Enums::from(StringBackedProbe::Active, StringBackedProbe::class));
});
