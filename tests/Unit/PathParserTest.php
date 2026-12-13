<?php

declare(strict_types=1);

namespace Stride\Tests\Unit;

use Stride\Compiler\PathParser;

use function Stride\Tests\assertCount;
use function Stride\Tests\assertNull;
use function Stride\Tests\assertSame;
use function Stride\Tests\fail;
use function Stride\Tests\test;

test('path parser accepts a static path', function (): void {
    $parsed = (new PathParser())->parse('/users') ?? fail('cannot parse /users');

    assertSame('/users', $parsed->path);
    assertSame('/users', $parsed->shape);
    assertCount(0, $parsed->params);
});

test('path parser records typed parameters and shapes', function (): void {
    $parsed = (new PathParser())->parse('/users/{id:int}/posts/{slug:slug}') ?? fail('cannot parse the typed path');

    assertSame('/users/{id:int}/posts/{slug:slug}', $parsed->path);
    assertSame('/users/{}/posts/{}', $parsed->shape);
    assertCount(2, $parsed->params);
    assertSame('id', $parsed->params[0]->name);
    assertSame('int', $parsed->params[0]->type);
    assertSame('slug', $parsed->params[1]->type);
});

test('path parser accepts an optional final parameter with a default', function (): void {
    $parsed = (new PathParser())->parse('/users/{page:int=2}') ?? fail('cannot parse the optional path');

    assertCount(1, $parsed->params);
    assertSame(true, $parsed->params[0]->optional);
    assertSame(true, $parsed->params[0]->hasDefault);
    assertSame(2, $parsed->params[0]->default);
});

test('path parser accepts int range constraints', function (): void {
    $parsed = (new PathParser())->parse('/users/{id:int(min=1,max=99)}') ?? fail('cannot parse the ranged path');

    assertSame(1, $parsed->params[0]->min);
    assertSame(99, $parsed->params[0]->max);
});

test('path parser rejects an optional parameter before the last segment', function (): void {
    $error = null;
    assertNull((new PathParser())->parse('/users/{id?}/posts', $error));
    assertSame("optional route parameter 'id' must be the final segment", $error);
});

test('path parser rejects duplicate parameter names', function (): void {
    $error = null;
    assertNull((new PathParser())->parse('/users/{id}/{id}', $error));
    assertSame("duplicate route parameter 'id'", $error);
});

test('path parser rejects unsupported parameter types and custom regex', function (): void {
    $error = null;
    assertNull((new PathParser())->parse('/users/{id:float}', $error));
    assertSame("unsupported route parameter type 'float' in '{id:float}'", $error);

    $error = null;
    assertNull((new PathParser())->parse('/users/{id:\d+}', $error));
    assertSame('malformed route parameter: {id:\d+}', $error);
});

test('path parser rejects constraints on non-int parameters', function (): void {
    $error = null;
    assertNull((new PathParser())->parse('/users/{slug:slug(min=1)}', $error));
    assertSame("constraints are only supported on int parameters ('{slug:slug(min=1)}')", $error);
});

test('path parser rejects a non-integer default for int', function (): void {
    $error = null;
    assertNull((new PathParser())->parse('/users/{page:int=x}', $error));
    assertSame("default for int parameter 'page' must be an integer", $error);
});

test('path parser rejects a default outside int constraints', function (): void {
    $error = null;
    assertNull((new PathParser())->parse('/users/{id:int(min=10)=5}', $error));
    assertSame("default for int parameter 'id' violates its constraints", $error);
});

test('path parser rejects typed defaults that fail their type', function (): void {
    $error = null;
    assertNull((new PathParser())->parse('/files/{id:uuid=not-a-uuid}', $error));
    assertSame("default for uuid parameter 'id' must be a valid uuid", $error);

    $error = null;
    assertNull((new PathParser())->parse('/files/{name:slug=Two_Words}', $error));
    assertSame("default for slug parameter 'name' must be a valid slug", $error);
});

test('path parser rejects duplicate and out-of-range int constraints', function (): void {
    $error = null;
    assertNull((new PathParser())->parse('/users/{id:int(min=1,min=2)}', $error));
    assertSame("duplicate constraint 'min' in '{id:int(min=1,min=2)}'", $error);

    $error = null;
    assertNull((new PathParser())->parse('/users/{id:int(min=99999999999999999999)}', $error));
    assertSame("invalid constraint 'min=99999999999999999999' in '{id:int(min=99999999999999999999)}'", $error);

    $error = null;
    assertNull((new PathParser())->parse('/users/{id:int=99999999999999999999}', $error));
    assertSame("default for int parameter 'id' is out of range", $error);
});

test('path parser strips trailing slashes and joins parts', function (): void {
    assertSame('/api/v1/users', PathParser::join('/api/', 'v1', '/users/'));
    assertSame('/', PathParser::join());
    assertSame('/users', PathParser::join('/users', '/'));
    assertSame('/users', PathParser::parentShape('/users/{id}'));
    assertSame('/', PathParser::parentShape('/{id}'));
});
