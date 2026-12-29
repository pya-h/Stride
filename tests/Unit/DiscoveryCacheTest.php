<?php

declare(strict_types=1);

use Stride\Compiler\Discovery;

use function Stride\Tests\assertCount;
use function Stride\Tests\assertSame;
use function Stride\Tests\tempDirectory;
use function Stride\Tests\test;
use function Stride\Tests\writeFiles;

test('discovery: persistent graph cache reuses unchanged fragments and invalidates edits', function (): void {
    $root = tempDirectory('discovery-cache');
    writeFiles($root, [
        'src/One.php' => "<?php\nnamespace App;\nfinal class One {}\n",
    ]);
    $cache = $root . '/.stride/graph.json';
    $discovery = new Discovery();

    $first = $discovery->scan([$root . '/src'], $cache, 'test-version');
    assertCount(1, $first);
    assertSame('App\\One', $first[0]->class);

    $cached = json_decode((string) file_get_contents($cache), true);
    assertSame('test-version', $cached['compiler'] ?? null);
    assertCount(1, $cached['files'] ?? []);
    $cacheContent = (string) file_get_contents($cache);

    $discovery->scan([$root . '/src'], $cache, 'test-version');
    assertSame($cacheContent, (string) file_get_contents($cache));

    file_put_contents($root . '/src/One.php', "<?php\nnamespace App;\nfinal class Renamed {}\n");
    $second = $discovery->scan([$root . '/src'], $cache, 'test-version');
    assertCount(1, $second);
    assertSame('App\\Renamed', $second[0]->class);
});

test('discovery: cache stores relative paths and drops removed files', function (): void {
    $root = tempDirectory('discovery-cache-relative');
    writeFiles($root, [
        'src/One.php' => "<?php\nnamespace App;\nfinal class One {}\n",
    ]);
    $cache = $root . '/.stride/graph.json';
    $discovery = new Discovery();

    $first = $discovery->scan([$root . '/src'], $cache, 'test-version');
    assertCount(1, $first);
    $cached = json_decode((string) file_get_contents($cache), true);
    assertSame(['src/One.php'], array_keys($cached['files'] ?? []));

    rename($root . '/src/One.php', $root . '/src/Two.php');
    $second = $discovery->scan([$root . '/src'], $cache, 'test-version');
    assertCount(1, $second);
    $cached = json_decode((string) file_get_contents($cache), true);
    assertSame(['src/Two.php'], array_keys($cached['files'] ?? []));

    unlink($root . '/src/Two.php');
    $third = $discovery->scan([$root . '/src'], $cache, 'test-version');
    assertCount(0, $third);
    $cached = json_decode((string) file_get_contents($cache), true);
    assertSame([], $cached['files'] ?? []);
});
