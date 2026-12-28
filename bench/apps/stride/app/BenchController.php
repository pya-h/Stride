<?php

declare(strict_types=1);

namespace Bench\Stride;

use Bench\Stride\Http\RouteMiddleware;
use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Middleware;
use Stride\Attributes\Post;
use Stride\Attributes\Returns;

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
    #[Returns(201)]
    public function create(CreateUserDto $dto): array
    {
        return [
            'id' => 1001,
            'name' => $dto->name,
            'email' => $dto->email,
            'age' => $dto->age,
        ];
    }

    #[Get('/middleware')]
    #[Middleware(RouteMiddleware::class)]
    public function middleware(): array
    {
        return ['ok' => true, 'middleware' => 4];
    }
}
