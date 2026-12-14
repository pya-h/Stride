<?php

declare(strict_types=1);

namespace Stride\Tests\Unit;

use InvalidArgumentException;
use JsonException;
use Stride\Http\HttpException;
use Stride\Http\Request;
use Stride\Http\Response;

use function Stride\Tests\assertContains;
use function Stride\Tests\assertCount;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\assertTrue;
use function Stride\Tests\runCommand;
use function Stride\Tests\test;

test('response json sets a safe content type and encodes unescaped slashes', function (): void {
    $response = Response::json(['url' => 'https://example.com/a/b']);

    assertSame(200, $response->status);
    assertSame('application/json; charset=utf-8', $response->headers['content-type']);
    assertContains('https://example.com/a/b', $response->body);
});

test('response header mutation clones instead of mutating', function (): void {
    $original = Response::json(['ok' => true]);
    $changed = $original->withHeader('X-Test', 'yes');

    assertSame(false, isset($original->headers['x-test']));
    assertSame('yes', $changed->headers['x-test']);
});

test('response rejects crlf and invalid header names', function (): void {
    assertThrows(InvalidArgumentException::class, static fn (): Response => Response::text('x')->withHeader('X-Test', "a\r\nInjected: 1"));
    assertThrows(InvalidArgumentException::class, static fn (): Response => Response::text('x')->withHeader('Bad Name', 'x'));
});

test('request headers are case insensitive', function (): void {
    $request = new Request('get', '/', [], ['x-api-key' => 'secret']);

    assertSame('GET', $request->method);
    assertSame('secret', $request->header('X-Api-Key'));
    assertSame(null, $request->header('missing'));
});

test('request json decodes once and rejects invalid json', function (): void {
    $request = new Request('POST', '/', [], [], '{"a":1}');
    assertSame(['a' => 1], $request->json());
    assertSame(['a' => 1], $request->json());

    $empty = new Request('POST', '/');
    assertSame(null, $empty->json());

    $invalid = new Request('POST', '/', [], [], '{oops');
    $error = assertThrows(HttpException::class, static fn (): mixed => $invalid->json());
    assertSame(400, $error->status);
    assertSame('invalid_json', $error->errorCode);
});

test('request constructor normalizes header names to lowercase', function (): void {
    $request = new Request('GET', '/', [], ['X-Api-Key' => 'secret', 'Content-Type' => 'text/plain']);

    assertSame('secret', $request->header('x-api-key'));
    assertSame(['x-api-key' => 'secret', 'content-type' => 'text/plain'], $request->headers);
});

test('response rejects out of range statuses in constructors', function (): void {
    assertThrows(InvalidArgumentException::class, static fn (): Response => new Response(99));
    assertThrows(InvalidArgumentException::class, static fn (): Response => new Response(600));
    assertThrows(InvalidArgumentException::class, static fn (): HttpException => new HttpException(999, 'bad'));
});

test('response constructor normalizes duplicate case-variant headers', function (): void {
    $response = new Response(200, ['X-Test' => 'first', 'x-test' => 'second']);

    assertSame(['x-test' => 'second'], $response->headers);
    assertCount(1, $response->headers);
});

test('json encoding failure is reported as a runtime error', function (): void {
    assertThrows(JsonException::class, static fn (): string => json_encode("\xB1\x31", JSON_THROW_ON_ERROR));
});

test('stream responses materialize through bufferedBody once', function (): void {
    $response = Response::stream(['a', '-', new class () implements \Stringable {
        public function __toString(): string
        {
            return 'c';
        }
    }], 201, ['x-test' => 'yes']);

    assertSame(201, $response->status);
    assertSame('a-c', $response->bufferedBody());
    assertSame(null, $response->stream);
    assertSame('a-c', $response->bufferedBody(), 'the materialized body stays available');
});

test('stream responses reject non-string chunks when read', function (): void {
    $response = Response::text('');
    $response->stream = [[1, 2]];

    assertThrows(\RuntimeException::class, static fn (): string => $response->bufferedBody());
});

test('streamed files are chunked and carry their length', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'stride-stream-');
    assertTrue(is_string($path));
    file_put_contents($path, '0123456789');
    try {
        $response = Response::streamFile($path, chunkSize: 3);
        assertSame('10', $response->headers['content-length']);
        assertTrue(isset($response->headers['content-type']));
        assertSame('0123456789', $response->bufferedBody());
    } finally {
        unlink($path);
    }

    assertThrows(InvalidArgumentException::class, static fn (): Response => Response::streamFile($path));
    assertThrows(InvalidArgumentException::class, static fn (): Response => Response::streamFile(__FILE__, chunkSize: 0));
});

test('sse frames string and array events', function (): void {
    $response = Response::sse([
        'one',
        "two\nlines",
        ['event' => 'tick', 'id' => '9', 'retry' => 100, 'data' => 'three'],
    ], ['content-type' => 'text/x-custom']);

    assertSame('text/x-custom', $response->headers['content-type'], 'caller headers win over defaults');
    assertSame('no-cache', $response->headers['cache-control']);
    assertSame(
        "data: one\n\ndata: two\ndata: lines\n\nevent: tick\nid: 9\nretry: 100\ndata: three\n\n",
        $response->bufferedBody(),
    );
});

test('sse rejects CR or LF in event and id fields', function (): void {
    assertThrows(
        InvalidArgumentException::class,
        static fn (): string => Response::sse([['event' => "a\nb", 'data' => 'x']])->bufferedBody(),
    );
    assertThrows(
        InvalidArgumentException::class,
        static fn (): string => Response::sse([['id' => "a\rb", 'data' => 'x']])->bufferedBody(),
    );
});

test('send drains output buffers and echoes stream chunks', function (): void {
    $code = <<<'PHP'
require $argv[1];
$levels = [];
\Stride\Http\Response::stream((static function () use (&$levels): \Generator {
    $levels[] = ob_get_level();
    yield 'a';
    $levels[] = ob_get_level();
    yield 'b';
})())->send();
// a buffer that can be flushed but not removed must not hang send()
ob_start(null, 0, PHP_OUTPUT_HANDLER_CLEANABLE | PHP_OUTPUT_HANDLER_FLUSHABLE);
\Stride\Http\Response::stream((static function () use (&$levels): \Generator {
    $levels[] = ob_get_level();
    yield 'c';
    $levels[] = ob_get_level();
    yield 'd';
})())->send();
fwrite(STDERR, implode(',', $levels));
PHP;

    $result = runCommand([
        PHP_BINARY,
        '-d', 'output_buffering=4096',
        '-r', $code,
        '--',
        dirname(__DIR__, 2) . '/src/autoload.php',
    ]);

    assertSame(0, $result['code'], $result['stderr']);
    assertSame('abcd', $result['stdout'], 'a non-removable buffer keeps its tail until shutdown');
    assertSame('0,0,1,1', $result['stderr'], 'the stream must run without the implicit output buffer');
});
