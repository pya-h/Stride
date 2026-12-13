<?php

declare(strict_types=1);

namespace Stride\Tests;

final class AssertionFailed extends \RuntimeException {}

final class Harness
{
    /** @var list<array{name: string, file: string, test: callable}> */
    public static array $tests = [];

    /** @var list<string> */
    public static array $temporaryDirectories = [];

    public static int $assertions = 0;

    public static ?string $currentFile = null;

    public static function test(string $name, callable $test): void
    {
        self::$tests[] = [
            'name' => $name,
            'file' => self::$currentFile ?? 'unknown',
            'test' => $test,
        ];
    }
}

function test(string $name, callable $test): void
{
    Harness::test($name, $test);
}

function fail(string $message): never
{
    throw new AssertionFailed($message);
}

function assertSame(mixed $expected, mixed $actual, string $message = ''): void
{
    Harness::$assertions++;
    if ($expected !== $actual) {
        fail(($message === '' ? '' : $message . ': ') . 'expected ' . export($expected) . ', got ' . export($actual));
    }
}

function assertTrue(mixed $actual, string $message = ''): void
{
    assertSame(true, $actual, $message);
}

function assertFalse(mixed $actual, string $message = ''): void
{
    assertSame(false, $actual, $message);
}

function assertNull(mixed $actual, string $message = ''): void
{
    assertSame(null, $actual, $message);
}

function assertNotNull(mixed $actual, string $message = ''): void
{
    Harness::$assertions++;
    if ($actual === null) {
        fail(($message === '' ? '' : $message . ': ') . 'expected a value, got null');
    }
}

/** @param array<mixed> $actual */
function assertCount(int $expected, array $actual, string $message = ''): void
{
    assertSame($expected, count($actual), $message);
}

/** @param array<mixed> $array */
function assertKey(string $key, array $array, string $message = ''): void
{
    Harness::$assertions++;
    if (!array_key_exists($key, $array)) {
        fail(($message === '' ? '' : $message . ': ') . 'array has no key ' . export($key) . '; keys: ' . implode(', ', array_keys($array)));
    }
}

function assertContains(string $needle, string $haystack, string $message = ''): void
{
    Harness::$assertions++;
    if (!str_contains($haystack, $needle)) {
        fail(($message === '' ? '' : $message . ': ') . export($needle) . ' not found in ' . export($haystack));
    }
}

function assertNotContains(string $needle, string $haystack, string $message = ''): void
{
    Harness::$assertions++;
    if (str_contains($haystack, $needle)) {
        fail(($message === '' ? '' : $message . ': ') . export($needle) . ' unexpectedly found in ' . export($haystack));
    }
}

function assertMatches(string $pattern, string $value, string $message = ''): void
{
    Harness::$assertions++;
    if (preg_match($pattern, $value) !== 1) {
        fail(($message === '' ? '' : $message . ': ') . export($value) . ' does not match ' . $pattern);
    }
}

/** @return \Throwable */
/**
 * @template T of \Throwable
 * @param class-string<T> $class
 * @return T
 */
function assertThrows(string $class, callable $callback, string $message = ''): \Throwable
{
    Harness::$assertions++;
    try {
        $callback();
    } catch (\Throwable $error) {
        if (!$error instanceof $class) {
            fail(($message === '' ? '' : $message . ': ') . 'expected ' . $class . ', got ' . $error::class . ': ' . $error->getMessage());
        }

        return $error;
    }

    fail(($message === '' ? '' : $message . ': ') . 'expected ' . $class . ', nothing was thrown');
}

function export(mixed $value): string
{
    if (is_string($value)) {
        $value = strlen($value) > 400 ? substr($value, 0, 400) . '...' : $value;

        return var_export($value, true);
    }

    return var_export($value, true);
}
