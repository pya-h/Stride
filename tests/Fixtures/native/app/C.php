<?php

declare(strict_types=1);

namespace Parity;

use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Name;
use Stride\Attributes\Post;
use Stride\Http\Request;

#[Controller('')]
final class C
{
    private function answer(string $handler, Request $request): array
    {
        return ['handler' => $handler, 'params' => $request->params];
    }

    #[Get('/health')]
    #[Name('health')]
    public function health(Request $request): array
    {
        return $this->answer('health', $request);
    }

    #[Get('/users')]
    #[Name('users.index')]
    public function index(Request $request): array
    {
        return $this->answer('users.index', $request);
    }

    #[Post('/users')]
    #[Name('users.create')]
    public function create(Request $request): array
    {
        return $this->answer('users.create', $request);
    }

    #[Get('/users/me')]
    #[Name('users.me')]
    public function me(Request $request): array
    {
        return $this->answer('users.me', $request);
    }

    #[Get('/users/{id:int}')]
    #[Name('users.show')]
    public function show(int $id, Request $request): array
    {
        return $this->answer('users.show', $request);
    }

    #[Get('/files/{name:uuid}')]
    #[Name('files.show')]
    public function file(string $name, Request $request): array
    {
        return $this->answer('files.show', $request);
    }

    #[Get('/posts/{page:int=1}')]
    #[Name('posts.index')]
    public function posts(int $page, Request $request): array
    {
        return $this->answer('posts.index', $request);
    }

    #[Get('/ranges/{n:int(min=2,max=9)}')]
    #[Name('ranges.show')]
    public function range(int $n, Request $request): array
    {
        return $this->answer('ranges.show', $request);
    }

    #[Get('/a/static/{x:int}')]
    #[Name('a.typed')]
    public function typed(int $x, Request $request): array
    {
        return $this->answer('a.typed', $request);
    }

    #[Get('/a/{y}/z')]
    #[Name('a.loose')]
    public function loose(string $y, Request $request): array
    {
        return $this->answer('a.loose', $request);
    }
}
