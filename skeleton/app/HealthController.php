<?php

declare(strict_types=1);

namespace App;

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('/health')]
final class HealthController
{
    #[Get]
    public function index(): array
    {
        return ['status' => 'ok'];
    }
}
