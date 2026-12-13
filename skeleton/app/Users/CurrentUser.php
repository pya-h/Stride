<?php

declare(strict_types=1);

namespace App\Users;

use Stride\Attributes\Provider;
use Stride\Http\Request;

#[Provider(scope: 'request')]
final class CurrentUser
{
    public function __construct(private readonly Request $request) {}

    public function id(): int
    {
        return (int) ($this->request->header('x-user-id') ?? 0);
    }
}
