<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Stride\Tests\AssertionFailed;
use Stride\Tests\Harness;

$filter = $argv[1] ?? null;
$files = [];
$iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator(__DIR__, FilesystemIterator::SKIP_DOTS),
);
foreach ($iterator as $file) {
    if (!$file->isFile() || !str_ends_with($file->getFilename(), 'Test.php')) {
        continue;
    }
    $files[] = $file->getPathname();
}
sort($files);

foreach ($files as $file) {
    Harness::$currentFile = substr($file, strlen(__DIR__) + 1);
    require $file;
}

$tests = Harness::$tests;
if ($filter !== null && $filter !== '') {
    $tests = array_values(array_filter(
        $tests,
        static fn (array $test): bool => str_contains($test['name'], $filter) || str_contains($test['file'], $filter),
    ));
}

$failures = [];
$currentFile = null;
$started = hrtime(true);

foreach ($tests as $test) {
    if ($test['file'] !== $currentFile) {
        $currentFile = $test['file'];
        echo "\n" . $currentFile . "\n";
    }
    try {
        ($test['test'])();
        echo '  ok  ' . $test['name'] . "\n";
    } catch (AssertionFailed $error) {
        $failures[] = [$test, $error];
        echo '  FAIL ' . $test['name'] . "\n";
        echo '       ' . str_replace("\n", "\n       ", $error->getMessage()) . "\n";
    } catch (Throwable $error) {
        $failures[] = [$test, $error];
        echo '  ERROR ' . $test['name'] . "\n";
        echo '       ' . $error::class . ': ' . $error->getMessage() . "\n";
        echo '       ' . $error->getFile() . ':' . $error->getLine() . "\n";
    }
}

$elapsed = (hrtime(true) - $started) / 1e6;
printf(
    "\n%d tests, %d assertions, %d failures in %.1f ms\n",
    count($tests),
    Harness::$assertions,
    count($failures),
    $elapsed,
);

exit($failures === [] ? 0 : 1);
