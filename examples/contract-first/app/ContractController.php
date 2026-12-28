<?php

declare(strict_types=1);

namespace Example\ContractFirst;

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('/')]
final class ContractController
{
    #[Get('/users')]
    public function listUsers(): array
    {
        return ['users' => []];
    }

    #[Get('/users/{id}')]
    public function showUser(string $id): array
    {
        return ['id' => $id];
    }
}
