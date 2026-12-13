<?php

declare(strict_types=1);

namespace Stride\PhpUnit;

use PHPUnit\Framework\TestCase;

final class StrideHarnessTest extends TestCase
{
    public function test_the_plain_php_harness_passes(): void
    {
        $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/tests/run.php');
        exec($command . ' 2>&1', $output, $status);

        self::assertSame(0, $status, implode("\n", $output));
    }
}
