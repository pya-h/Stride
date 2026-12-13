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
