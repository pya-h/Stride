<?php

declare(strict_types=1);

namespace App\Http\Middleware;

final class BenchMiddlewareTwo extends BenchHeader
{
    protected const HEADER = 'x-bench-mw-2';
}
