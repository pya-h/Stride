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

test('log: stream logger interpolates context and rejects bad levels', function (): void {
    $dir = tempDirectory('log-interpolate');
    $stream = fopen($dir . '/log.txt', 'w+');
    if (!is_resource($stream)) {
        fail('cannot open stream');
    }
    $logger = new StreamLogger($stream);
    $logger->info('User {id} did {action}', ['id' => 42, 'action' => 'login']);
    $err = assertThrows(\InvalidArgumentException::class, static function () use ($logger): void {
        $logger->log('bogus-level', 'x');
    });
    assertTrue(str_contains($err->getMessage(), 'Invalid log level'));
    rewind($stream);
    $contents = (string) stream_get_contents($stream);
    assertContains('User 42 did login', $contents);
    fclose($stream);
});

test('log: json logger sanitizes context instead of throwing', function (): void {
    $dir = tempDirectory('log-json-sanitize');
    $stream = fopen($dir . '/log.json', 'w+');
    if (!is_resource($stream)) {
        fail('cannot open stream');
    }
    $logger = new JsonLogger($stream);
    $resource = fopen('php://temp', 'r');
    $logger->error('failed {code}', [
        'code' => 7,
        'exception' => new RuntimeException('boom'),
        'handle' => $resource,
        'object' => new stdClass(),
    ]);
    if (is_resource($resource)) {
        fclose($resource);
    }
    rewind($stream);
    $data = json_decode(trim((string) stream_get_contents($stream)), true);
    assertSame('failed 7', $data['message'] ?? null);
    assertSame('boom', $data['context']['exception']['message'] ?? null);
    assertSame('[resource]', $data['context']['handle'] ?? null);
    fclose($stream);
});

final class ThrowingStringable implements Stringable
{
    public function __toString(): string
    {
        throw new RuntimeException('__toString failed');
    }
}

test('log: throwing Stringable context and messages never crash the logger', function (): void {
    $dir = tempDirectory('log-throwing-stringable');
    $stream = fopen($dir . '/log.txt', 'w+');
    if (!is_resource($stream)) {
        fail('cannot open stream');
    }
    $logger = new StreamLogger($stream);
    $logger->info('value {bad}', ['bad' => new ThrowingStringable()]);
    $logger->info(new ThrowingStringable());
    rewind($stream);
    $contents = (string) stream_get_contents($stream);
    assertContains('value {bad}', $contents);
    assertContains('[unstringable', $contents);
    fclose($stream);

    $err = assertThrows(\InvalidArgumentException::class, static function () use ($logger): void {
        $logger->log(new ThrowingStringable(), 'x');
    });
    assertContains('Invalid log level', $err->getMessage());
});

test('log: json logger records unstringable objects without throwing', function (): void {
    $dir = tempDirectory('log-json-throwing-stringable');
    $stream = fopen($dir . '/log.json', 'w+');
    if (!is_resource($stream)) {
        fail('cannot open stream');
    }
    $logger = new JsonLogger($stream);
    $logger->error('bad {value}', ['value' => new ThrowingStringable()]);
    rewind($stream);
    $data = json_decode(trim((string) stream_get_contents($stream)), true);
    assertSame('bad {value}', $data['message'] ?? null);
    assertSame('__toString() failed', $data['context']['value']['__error'] ?? null);
    fclose($stream);
});

test('log: json logger survives circular context', function (): void {
    $dir = tempDirectory('log-json-circular');
    $stream = fopen($dir . '/log.json', 'w+');
    if (!is_resource($stream)) {
        fail('cannot open stream');
    }

    $logger = new JsonLogger($stream);
    $object = new stdClass();
    $object->self = $object;
    $logger->info('circular', ['value' => $object]);
    rewind($stream);
    $data = json_decode(trim((string) stream_get_contents($stream)), true);
    assertSame('circular', $data['message'] ?? null);
    assertSame('info', $data['level'] ?? null);
    fclose($stream);
});

final class PrivatePropObject
{
    private string $secret = 'hidden';

    public function secret(): string
    {
        return $this->secret;
    }
}

test('log: json logger records private object properties', function (): void {
    $dir = tempDirectory('log-json-private-props');
    $stream = fopen($dir . '/log.json', 'w+');
    if (!is_resource($stream)) {
        fail('cannot open stream');
    }

    $logger = new JsonLogger($stream);
    $object = new PrivatePropObject();
    $logger->info('obj', ['value' => $object]);
    rewind($stream);
    $data = json_decode(trim((string) stream_get_contents($stream)), true);
    assertSame('hidden', $data['context']['value']['properties']['secret'] ?? null);
    fclose($stream);
});

class ParentPrivateProps
{
    private string $parentSecret = 'parent';

    protected int $parentCount = 1;

    public function parentSecret(): string
    {
        return $this->parentSecret;
    }

    public function parentCountValue(): int
    {
        return $this->parentCount;
    }
}

final class ChildPrivateProps extends ParentPrivateProps
{
    private string $childSecret = 'child';

    public function childSecret(): string
    {
        return $this->childSecret;
    }
}

test('log: json logger records inherited private and protected object properties', function (): void {
    $dir = tempDirectory('log-json-inherited-props');
    $stream = fopen($dir . '/log.json', 'w+');
    if (!is_resource($stream)) {
        fail('cannot open stream');
    }

    $logger = new JsonLogger($stream);
    $object = new ChildPrivateProps();
    $logger->info('obj', ['value' => $object]);
    rewind($stream);
    $data = json_decode(trim((string) stream_get_contents($stream)), true);
    assertSame('parent', $data['context']['value']['properties']['parentSecret'] ?? null);
    assertSame(1, $data['context']['value']['properties']['parentCount'] ?? null);
    assertSame('child', $data['context']['value']['properties']['childSecret'] ?? null);
    fclose($stream);
});

class ShadowedParentProp
{
    private string $same = 'parent';

    public function parentSame(): string
    {
        return $this->same;
    }
}

final class ShadowedChildProp extends ShadowedParentProp
{
    private string $same = 'child';

    public function childSame(): string
    {
        return $this->same;
    }
}

final class NonArrayJsonSerializable implements JsonSerializable
{
    public function jsonSerialize(): mixed
    {
        return INF;
    }
}

test('log: json logger handles double-self-reference cycle, non-array JsonSerializable and shadowed private props', function (): void {
    $dir = tempDirectory('log-json-reg-fixes');
    $stream = fopen($dir . '/log.json', 'w+');
    if (!is_resource($stream)) {
        fail('cannot open stream');
    }

    $logger = new JsonLogger($stream);
    $node = new stdClass();
    $node->a = $node;
    $node->b = $node;
    $logger->info('cycle', ['node' => $node, 'js' => new NonArrayJsonSerializable(), 'shadow' => new ShadowedChildProp()]);
    rewind($stream);
    $data = json_decode(trim((string) stream_get_contents($stream)), true);
    assertSame(true, $data['context']['node']['properties']['a']['__circular'] ?? null);
    assertSame(true, $data['context']['node']['properties']['b']['__circular'] ?? null);
    assertSame('INF', $data['context']['js'] ?? null);
    // PHP's (array) cast yields child private property over parent private property.
    assertSame('child', $data['context']['shadow']['properties']['same'] ?? null);
    fclose($stream);
});
