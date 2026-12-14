<?php

declare(strict_types=1);

use Stride\Config\Config;
use Stride\Log\JsonLogger;
use Stride\Log\LoggerFactory;
use Stride\Log\StreamLogger;

use function Stride\Tests\assertContains;
use function Stride\Tests\assertFalse;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\assertTrue;
use function Stride\Tests\fail;
use function Stride\Tests\tempDirectory;
use function Stride\Tests\test;

if (!interface_exists('Psr\Log\LoggerInterface')) {
    return;
}

test('log: StreamLogger writes lines', function (): void {
    $dir = tempDirectory('log-stream');
    $target = $dir . '/log.txt';
    $stream = fopen($target, 'w+');
    if (!is_resource($stream)) {
        fail('cannot open stream');
    }

    $logger = new StreamLogger($stream);
    $logger->info('hello');
    $logger->error('oops', ['code' => 1]);
    rewind($stream);
    $contents = stream_get_contents($stream);
    assertContains('hello', $contents);
    assertContains('oops', $contents);
    fclose($stream);
});

test('log: JsonLogger writes JSON lines', function (): void {
    $dir = tempDirectory('log-json');
    $target = $dir . '/log.json';
    $stream = fopen($target, 'w+');
    if (!is_resource($stream)) {
        fail('cannot open stream');
    }

    $logger = new JsonLogger($stream);
    $logger->info('hello', ['code' => 1]);
    rewind($stream);
    $contents = stream_get_contents($stream);
    $lines = explode("\n", trim($contents));
    assertSame(1, count($lines));
    $data = json_decode($lines[0], true);
    assertSame('info', $data['level'] ?? null);
    assertSame('hello', $data['message'] ?? null);
    assertSame(['code' => 1], $data['context'] ?? null);
    fclose($stream);
});

test('log: LoggerFactory selects stream driver', function (): void {
    $dir = tempDirectory('log-factory');
    $target = $dir . '/log.txt';
    $config = new Config(['log' => ['driver' => 'stream', 'stream' => $target]]);
    $logger = LoggerFactory::create($config);
    assertTrue($logger instanceof StreamLogger);
});

test('log: LoggerFactory selects json driver', function (): void {
    $dir = tempDirectory('log-json-factory');
    $target = $dir . '/log.json';
    $config = new Config(['log' => ['driver' => 'json', 'stream' => $target]]);
    $logger = LoggerFactory::create($config);
    assertTrue($logger instanceof JsonLogger);
});

test('log: LoggerFactory rejects unknown driver', function (): void {
    $config = new Config(['log' => ['driver' => 'nope']]);
    $err = assertThrows(\InvalidArgumentException::class, static function () use ($config) {
        LoggerFactory::create($config);
    });
    assertTrue(str_contains($err->getMessage(), 'Unknown logger driver'));
});

test('log: core src has no references to optional log package', function (): void {
    $root = dirname(__DIR__, 3);
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src'));
    foreach ($iterator as $file) {
        if (!$file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }
        $contents = (string) file_get_contents($file->getPathname());
        assertFalse(str_contains($contents, 'Stride\\Log\\'), 'core src must not reference Stride\\Log: ' . $file->getPathname());
    }
});
