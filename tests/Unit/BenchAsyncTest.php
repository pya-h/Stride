<?php

declare(strict_types=1);

if (!defined('ASYNC_BENCH_LIB')) {
    define('ASYNC_BENCH_LIB', true);
}
require_once dirname(__DIR__, 2) . '/bench/async.php';

use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\test;

test('async benchmark supports the Fiber engine and enforces its single-worker limit', function (): void {
    $options = asyncBenchParseArgs([
        'bench/async.php',
        '--engines=fiber',
        '--scenarios=sim',
        '--workers=1',
    ]);
    assertSame(['fiber'], $options['engines']);
    assertSame(1, $options['workers']);

    assertThrows(
        InvalidArgumentException::class,
        static fn () => asyncBenchParseArgs(['bench/async.php', '--engines=fiber', '--scenarios=sim']),
    );
});
