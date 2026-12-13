<?php

declare(strict_types=1);

namespace Stride\Tests\Unit;

use Stride\Engine\NativeEngine;
use Stride\Kernel\Router;

use function Stride\Tests\assertSame;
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

test('both engines answer the same request', function (): void {
    foreach (['php', 'auto'] as $engine) {
        $router = oneRouteRouter($engine);
        assertSame(['route' => 1, 'params' => []], $router->match('GET', '/a'));
        assertSame(['GET', 'HEAD'], $router->allow('/a'));
    }
});
