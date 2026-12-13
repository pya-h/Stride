<?php

declare(strict_types=1);

namespace Stride\Http;

use Throwable;

interface ExceptionHandler
{
    public function render(Throwable $error, Request $request): Response;
}
