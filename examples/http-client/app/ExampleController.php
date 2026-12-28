<?php

declare(strict_types=1);

namespace Example\HttpClient;

use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Post;
use Stride\Attributes\Returns;

#[Controller('/api/users')]
final class ExampleController
{
    #[Get('/{id:int}')]
    #[Returns(200)]
    public function show(int $id): array
    {
        return ['id' => $id, 'name' => 'UpdatedUser ' . $id];
    }

    #[Get]
    #[Returns(200)]
    public function index(): array
    {
        return [
            'users' => [
                ['id' => 1, 'name' => 'Ada'],
                ['id' => 2, 'name' => 'Linus'],
            ],
        ];
    }

    #[Post('/')]
    #[Returns(200)]
    public function create(): array
    {
        return ['id' => 3, 'name' => 'NewUser'];
    }
}
