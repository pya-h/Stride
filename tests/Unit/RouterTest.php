<?php

declare(strict_types=1);

namespace Stride\Tests\Unit;

use Stride\Engine\NativeEngine;
use Stride\Kernel\Router;

use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\test;

function oneRouteRouter(string $engine): Router
{
    return new Router(
        ['GET' => ['/a' => 1]],
        ['GET' => ['a' => ["\0route" => 1]]],
        [1 => ['method' => 'GET', 'path' => '/a', 'params' => [], 'name' => null]],
        $engine,
    );
}

test('the router uses the native engine only when allowed and loaded', function (): void {
    assertSame('php', oneRouteRouter('php')->engine());
    assertSame(
        extension_loaded(NativeEngine::EXTENSION) ? 'native' : 'php',
        oneRouteRouter('auto')->engine(),
    );
});

/** @param array<string, array<string, mixed>> $params */
function paramRouteRouter(string $engine, array $params): Router
{
    return new Router(
        [],
        ['GET' => ["\0@" => ["\0route" => 1]]],
        [1 => ['method' => 'GET', 'path' => '/{id:int}', 'params' => $params, 'name' => null]],
        $engine,
    );
}

test('both engines reject int parameters outside the php int range', function (): void {
    $params = ['id' => ['type' => 'int', 'optional' => false, 'hasDefault' => false, 'default' => null]];
    foreach (['php', 'auto'] as $engine) {
        $router = paramRouteRouter($engine, $params);
        $error = assertThrows(\Stride\Http\HttpException::class, static fn (): array => $router->match('GET', '/99999999999999999999'));
        assertSame(404, $error->getCode());
        assertSame(
            ['route' => 1, 'params' => ['id' => '9223372036854775807']],
            $router->match('GET', '/9223372036854775807'),
        );
    }
});

test('the php router requires a leading slash in the path', function (): void {
    $params = ['id' => ['type' => 'string', 'optional' => false, 'hasDefault' => false, 'default' => null]];
    foreach (['php', 'auto'] as $engine) {
        $router = paramRouteRouter($engine, $params);
        $error = assertThrows(\Stride\Http\HttpException::class, static fn (): array => $router->match('GET', 'hello'));
        assertSame(404, $error->getCode());
    }
});

test('two router instances keep separate native tables', function (): void {
    $first = oneRouteRouter('auto');
    $second = new Router(
        ['GET' => ['/b' => 2]],
        ['GET' => ['b' => ["\0route" => 2]]],
        [2 => ['method' => 'GET', 'path' => '/b', 'params' => [], 'name' => null]],
        'auto',
    );

    assertSame(['route' => 1, 'params' => []], $first->match('GET', '/a'));
    assertSame(['route' => 2, 'params' => []], $second->match('GET', '/b'));
    assertSame(['GET', 'HEAD'], $first->allow('/a'));
    assertSame(['GET', 'HEAD'], $second->allow('/b'));
});

test('both engines answer the same request', function (): void {
    foreach (['php', 'auto'] as $engine) {
        $router = oneRouteRouter($engine);
        assertSame(['route' => 1, 'params' => []], $router->match('GET', '/a'));
        assertSame(['GET', 'HEAD'], $router->allow('/a'));
    }
});
