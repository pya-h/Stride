<?php

declare(strict_types=1);

namespace Bench\Stride;

use Bench\Stride\Http\RouteMiddleware;
use Stride\Attributes\Body;
use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Middleware;
use Stride\Attributes\Post;
use Stride\Http\Response as HttpResponse;

#[Controller('')]
final class BenchController
{
    #[Get('/health')]
    public function health(): array
    {
        return ['ok' => true];
    }

    #[Get('/users/{id:int}')]
    public function show(int $id): array
    {
        return ['id' => $id, 'label' => 'user-' . $id];
    }

    #[Post('/users')]
    public function create(#[Body] CreateUserDto $dto): HttpResponse
    {
        return HttpResponse::json([
            'id' => 1001,
            'name' => $dto->name,
            'email' => $dto->email,
            'age' => $dto->age,
        ], 201);
    }

    #[Get('/middleware')]
    #[Middleware(RouteMiddleware::class)]
    public function middleware(): array
    {
        return ['ok' => true, 'middleware' => 4];
    }
}
