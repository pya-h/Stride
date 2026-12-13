<?php

declare(strict_types=1);

namespace App;

use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Name;
use Stride\Attributes\Response;

#[Controller('/health')]
final class HealthController
{
    #[Get('')]
    #[Name('health')]
    #[Response(200)]
    public function index(): array
    {
        return ['status' => 'ok'];
    }
}
