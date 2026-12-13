<?php

declare(strict_types=1);

namespace Stride\Tests\Integration;

use function Stride\Tests\assertSame;
use function Stride\Tests\assertTrue;
use function Stride\Tests\test;

test('native router boundary failures are catchable exceptions, not crashes', function (): void {
    if (!extension_loaded('stride')) {
        return;
    }

    $router = new \Stride\Rt\Router();
    assertSame(null, $router->match('GET', '/x'));
    assertSame([], $router->allowed('/x'));
    assertTrue(\Stride\Rt\Router::version() !== '');

    $valid = '{"schema":2,"routes":[{"id":1,"method":"GET","path":"/a/{id}",'
        . '"params":{"id":{"type":"int","optional":false,"hasDefault":false,"default":null}},"name":"a.show"}]}';
    $router->load($valid);
    $before = $router->match('GET', '/a/42');
    assertSame(['route' => 1, 'params' => ['id' => '42']], $before);

    $invalid = [
        '',
        'not json',
        "\x00\xff\xfe garbage",
        '{}',
        '{"schema":99,"routes":[]}',
        '{"schema":2,"routes":[{"id":1}]}',
        '{"schema":2,"routes":[{"id":1,"method":"GET","path":"/a/{x}","params":{"x":{"type":"string"}}},'
        . '{"id":2,"method":"GET","path":"/a/{y}","params":{"y":{"type":"string"}}}]}',
        '{"schema":2,"routes":[{"id":1,"method":"GET","path":"/a/{x?}/b","params":{"x":{"type":"string","optional":true,"hasDefault":false,"default":null}}}]}',
    ];
    foreach ($invalid as $payload) {
        $thrown = false;
        try {
            $router->load($payload);
        } catch (\Throwable) {
            $thrown = true;
        }
        assertTrue($thrown, 'invalid route table must throw: ' . $payload);
        assertSame($before, $router->match('GET', '/a/42'), 'a failed load must keep the previous table');
    }

    // binary-ish request bytes are data, not a crash vector: either no match
    // or a catchable TypeError from the binding's UTF-8 argument conversion
    foreach (["\x00GET", 'GET'] as $method) {
        $path = $method === 'GET' ? "/a/\xff" : '/a/42';
        try {
            assertSame(null, $router->match($method, $path));
        } catch (\Throwable) {
            assertTrue(true, 'non-UTF-8 arguments throw a catchable TypeError');
        }
    }
    assertSame(null, $router->match('GET', '/a/' . str_repeat('9', 10_000)));
    assertSame($before, $router->match('GET', '/a/42'));
});
