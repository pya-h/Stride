<?php

declare(strict_types=1);

namespace Stride\Tests\Unit;

use InvalidArgumentException;
use Stride\Config\Config;
use Stride\Config\Env;
use Stride\Config\EnvFile;

use function Stride\env;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\tempDirectory;
use function Stride\Tests\test;
use function Stride\Tests\writeFiles;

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

test('env load honours a second project root', function (): void {
    $first = tempDirectory('env-first');
    writeFiles($first, ['.env' => "STRIDE_TEST_VALUE=one\n"]);
    $second = tempDirectory('env-second');
    writeFiles($second, ['.env' => "STRIDE_TEST_VALUE=two\nSTRIDE_TEST_OTHER=bee\n"]);

    Env::load($first);
    assertSame('one', env('STRIDE_TEST_VALUE'));

    Env::load($second);
    assertSame('two', env('STRIDE_TEST_VALUE'));
    assertSame('bee', env('STRIDE_TEST_OTHER'));
});

test('env file parser follows the loader line rules', function (): void {
    $root = tempDirectory('env-file');
    writeFiles($root, [
        '.env' => implode("\n", [
            '# comment',
            '',
            '  PLAIN = value  ',
            'WITH_EQUALS=a=b=c',
            'DOUBLE="quoted value"',
            "SINGLE='single value'",
            'MISMATCHED="open',
            'NO_EQUALS_LINE',
            'DUPLICATE=first',
            'DUPLICATE=second',
            '',
        ]),
    ]);

    assertSame([
        'PLAIN' => 'value',
        'WITH_EQUALS' => 'a=b=c',
        'DOUBLE' => 'quoted value',
        'SINGLE' => 'single value',
        'MISMATCHED' => '"open',
        'DUPLICATE' => 'second',
    ], EnvFile::parse($root . '/.env'));
    assertSame([], EnvFile::parse($root . '/missing.env'));
});

test('config typed getters reject missing and mistyped values', function (): void {
    $config = new Config(['value' => 'not-an-int']);

    assertThrows(InvalidArgumentException::class, static fn (): int => $config->int('missing'));
    assertThrows(InvalidArgumentException::class, static fn (): int => $config->int('value'));
    assertThrows(InvalidArgumentException::class, static fn (): string => $config->string('value2'));
});
