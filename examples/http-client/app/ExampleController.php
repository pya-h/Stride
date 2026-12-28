<?php

declare(strict_types=1);

namespace Example\HttpClient;

use Stride\Attributes\Controller;
use Stride\Attributes\Get;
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
        return ['users' => []];
    }
}
