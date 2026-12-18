<?php

declare(strict_types=1);

namespace Stride\Tests\Unit;

use InvalidArgumentException;
use Stride\Compiler\EnvGenerator;

use function Stride\Tests\assertContains;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\assertTrue;
use function Stride\Tests\lintFile;
use function Stride\Tests\runCommand;
use function Stride\Tests\tempDirectory;
use function Stride\Tests\test;
use function Stride\Tests\writeFiles;

test('env generator maps snake and nested keys to sorted camelCase paths', function (): void {
    $generator = EnvGenerator::fromValues([
        'WHATEVER__INNER_FIELD_ONE' => '42',
        'FIELD_ONE' => 'hello',
        'BOOL_ENABLED' => 'true',
    ]);

    assertSame([
        'enabled' => ['type' => 'bool', 'value' => 'true'],
        'fieldOne' => ['type' => 'string', 'value' => 'hello'],
        'whatever' => [
            'children' => [
                'innerFieldOne' => ['type' => 'int', 'value' => '42'],
            ],
        ],
    ], $generator->tree());
});

test('env generator detects scalar and date types', function (): void {
    assertSame('int', EnvGenerator::detect('42'));
    assertSame('int', EnvGenerator::detect('-7'));
    assertSame('int', EnvGenerator::detect('+3'));
    assertSame('float', EnvGenerator::detect('1.5'));
    assertSame('float', EnvGenerator::detect('1e3'));
    assertSame('bool', EnvGenerator::detect('true'));
    assertSame('bool', EnvGenerator::detect('FALSE'));
    assertSame('date', EnvGenerator::detect('2026-01-02'));
    assertSame('date', EnvGenerator::detect('2026-01-02 10:30:00'));
    assertSame('string', EnvGenerator::detect('hello'));
    assertSame('string', EnvGenerator::detect(''));
});

test('env generator strips and applies forced type prefixes', function (): void {
    $generator = EnvGenerator::fromValues([
        'INT_COUNT' => '42',
        'FLOAT_RATIO' => '1.5',
        'FLOAT_WHOLE' => '2',
        'BOOL_ENABLED' => 'true',
        'DATE_START' => '2026-01-02',
        'INT_CFG__PORT' => '8080',
        'FOO__INT_BAR' => '7',
    ]);

    assertSame([
        'cfg' => [
            'children' => [
                'port' => ['type' => 'int', 'value' => '8080'],
            ],
        ],
        'count' => ['type' => 'int', 'value' => '42'],
        'enabled' => ['type' => 'bool', 'value' => 'true'],
        'foo' => [
            'children' => [
                'intBar' => ['type' => 'int', 'value' => '7'],
            ],
        ],
        'ratio' => ['type' => 'float', 'value' => '1.5'],
        'start' => ['type' => 'date', 'value' => '2026-01-02'],
        'whole' => ['type' => 'float', 'value' => '2'],
    ], $generator->tree());
});

test('env generator rejects forced types that contradict values', function (): void {
    $cases = [
        ['INT_BAD' => 'abc'],
        ['FLOAT_BAD' => 'abc'],
        ['BOOL_BAD' => '1'],
        ['DATE_BAD' => 'not a date'],
    ];
    foreach ($cases as $values) {
        $key = (string) array_key_first($values);
        $error = assertThrows(InvalidArgumentException::class, static fn (): EnvGenerator => EnvGenerator::fromValues($values));
        assertContains($key, $error->getMessage());
    }
});

test('env generator rejects key collisions and invalid names', function (): void {
    $duplicate = assertThrows(
        InvalidArgumentException::class,
        static fn (): EnvGenerator => EnvGenerator::fromValues(['INT_FOO' => '1', 'FOO' => '2']),
    );
    assertContains('INT_FOO', $duplicate->getMessage());
    assertContains('FOO', $duplicate->getMessage());
    assertContains('both map to', $duplicate->getMessage());

    $leafThenGroup = assertThrows(
        InvalidArgumentException::class,
        static fn (): EnvGenerator => EnvGenerator::fromValues(['A' => '1', 'A__B' => '2', 'A_B' => '3']),
    );
    assertContains('A', $leafThenGroup->getMessage());
    assertContains('A__B', $leafThenGroup->getMessage());
    assertContains('both a value and a group', $leafThenGroup->getMessage());

    $groupThenLeaf = assertThrows(
        InvalidArgumentException::class,
        static fn (): EnvGenerator => EnvGenerator::fromValues(['A__B' => '2', 'A' => '1']),
    );
    assertContains('A__B', $groupThenLeaf->getMessage());
    assertContains('A', $groupThenLeaf->getMessage());

    $badName = assertThrows(
        InvalidArgumentException::class,
        static fn (): EnvGenerator => EnvGenerator::fromValues(['1BAD' => '1']),
    );
    assertContains('1BAD', $badName->getMessage());

    $badChar = assertThrows(
        InvalidArgumentException::class,
        static fn (): EnvGenerator => EnvGenerator::fromValues(['BAD-NAME' => '1']),
    );
    assertContains('BAD-NAME', $badChar->getMessage());

    $emptySegment = assertThrows(
        InvalidArgumentException::class,
        static fn (): EnvGenerator => EnvGenerator::fromValues(['A____B' => '1']),
    );
    assertContains('A____B', $emptySegment->getMessage());

    $noName = assertThrows(
        InvalidArgumentException::class,
        static fn (): EnvGenerator => EnvGenerator::fromValues(['INT_' => '1']),
    );
    assertContains('INT_', $noName->getMessage());

    $caseOnly = assertThrows(
        InvalidArgumentException::class,
        static fn (): EnvGenerator => EnvGenerator::fromValues(['FOO_BAR' => '1', 'FOOBAR' => '2']),
    );
    assertContains('differ only by case', $caseOnly->getMessage());
});

test('env generator renders class and array source exactly', function (): void {
    $generator = EnvGenerator::fromValues([
        'NAME' => 'Stride',
        'INT_PORT' => '8080',
        'BOOL_FLAG' => 'true',
        'DATE_STARTED' => '2026-01-02',
        'FLOAT_RATIO' => '1.5',
        'NESTED__INNER_ONE' => '42',
    ]);

    assertSame(<<<'PHP'
<?php

declare(strict_types=1);

// Generated by stride env:gen from .env — do not edit.

namespace App;

final class Env
{
    public static function flag(): bool
    {
        return true;
    }

    public static function name(): string
    {
        return 'Stride';
    }

    public static function nested(): EnvNested
    {
        return new EnvNested();
    }

    public static function port(): int
    {
        return 8080;
    }

    public static function ratio(): float
    {
        return 1.5;
    }

    public static function started(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-01-02');
    }
}

final class EnvNested
{
    public static function innerOne(): int
    {
        return 42;
    }
}

PHP, $generator->classCode('App\\'));

    assertSame(<<<'PHP'
<?php

declare(strict_types=1);

// Generated by stride env:gen from custom.env — do not edit.

return [
    'flag' => true,
    'name' => 'Stride',
    'nested' => [
        'innerOne' => 42,
    ],
    'port' => 8080,
    'ratio' => 1.5,
    'started' => '2026-01-02',
];

PHP, $generator->arrayCode('custom.env'));

    $noNamespace = $generator->classCode('');
    assertTrue(!str_contains($noNamespace, 'namespace '));
    $error = assertThrows(InvalidArgumentException::class, static fn (): string => $generator->classCode('App\\\\Bad'));
    assertContains('invalid namespace', $error->getMessage());
});

test('env generator emits loadable typed classes and arrays', function (): void {
    $generator = EnvGenerator::fromValues([
        'NAME' => 'Stride',
        'INT_PORT' => '8080',
        'BOOL_FLAG' => 'true',
        'DATE_STARTED' => '2026-01-02',
        'FLOAT_RATIO' => '1.5',
        'NESTED__INNER_ONE' => '42',
    ]);
    $root = tempDirectory('env-codegen');
    $classFile = $root . '/env.php';
    $arrayFile = $root . '/env-array.php';
    writeFiles($root, [
        'env.php' => $generator->classCode('App\\EnvGen\\'),
        'env-array.php' => $generator->arrayCode(),
    ]);

    lintFile($classFile);
    lintFile($arrayFile);

    $script = <<<'PHP'
require $argv[1];
var_export([
    \App\EnvGen\Env::port(),
    \App\EnvGen\Env::ratio(),
    \App\EnvGen\Env::flag(),
    \App\EnvGen\Env::name(),
    \App\EnvGen\Env::started() instanceof \DateTimeImmutable,
    \App\EnvGen\Env::started()->format('Y-m-d'),
    \App\EnvGen\Env::nested()->innerOne(),
]);
PHP;
    $result = runCommand([PHP_BINARY, '-r', $script, $classFile]);
    assertSame(0, $result['code'], $result['stderr']);
    assertSame(<<<'TXT'
array (
  0 => 8080,
  1 => 1.5,
  2 => true,
  3 => 'Stride',
  4 => true,
  5 => '2026-01-02',
  6 => 42,
)
TXT, $result['stdout']);

    $array = require $arrayFile;
    assertSame([
        'flag' => true,
        'name' => 'Stride',
        'nested' => ['innerOne' => 42],
        'port' => 8080,
        'ratio' => 1.5,
        'started' => '2026-01-02',
    ], $array);
});
