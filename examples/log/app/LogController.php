<?php

declare(strict_types=1);

namespace Example\Log;

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('/log')]
final class LogController
{
    public function __construct(private readonly LoggerService $loggerService)
    {
    }

    #[Get('/hello')]
    public function hello(): array
    {
        $this->loggerService->log('hello from Stride');

        return ['ok' => true];
    }
}
