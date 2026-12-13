<?php

declare(strict_types=1);

namespace Stride\Tests\Unit;

use InvalidArgumentException;
use Stride\Http\Urls;

use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\test;

enum UrlStatus: string
{
    case Active = 'active';
}

function urls(): Urls
{
    return new Urls([
        'users.show' => [
            'path' => '/users/{id}',
            'params' => ['id' => ['optional' => false]],
        ],
        'users.index' => [
            'path' => '/users/{page}',
            'params' => ['page' => ['optional' => true]],
        ],
        'users.posts.show' => [
            'path' => '/users/{id}/posts/{post}',
            'params' => [
                'id' => ['optional' => false],
                'post' => ['optional' => false],
            ],
        ],
    ]);
}

test('url generation fills required parameters and encodes them', function (): void {
    assertSame('/users/42', urls()->to('users.show', ['id' => 42]));
    assertSame('/users/a%20b', urls()->to('users.show', ['id' => 'a b']));
    assertSame('/users/1/posts/2', urls()->to('users.posts.show', ['id' => 1, 'post' => 2]));
});

test('url generation omits an optional trailing parameter', function (): void {
    assertSame('/users', urls()->to('users.index'));
    assertSame('/users/3', urls()->to('users.index', ['page' => 3]));
});

test('url generation rejects an unknown name', function (): void {
    assertThrows(InvalidArgumentException::class, static fn (): string => urls()->to('users.missing'));
});

test('url generation rejects a missing required parameter', function (): void {
    assertThrows(InvalidArgumentException::class, static fn (): string => urls()->to('users.show'));
});

test('url generation accepts backed enum and boolean parameters', function (): void {
    assertSame('/users/active', urls()->to('users.show', ['id' => UrlStatus::Active]));
    assertSame('/users/1', urls()->to('users.show', ['id' => true]));
    assertSame('/users/0', urls()->to('users.show', ['id' => false]));
});

test('url generation rejects an unknown parameter', function (): void {
    assertThrows(
        InvalidArgumentException::class,
        static fn (): string => urls()->to('users.show', ['id' => 1, 'extra' => 2]),
    );
});
