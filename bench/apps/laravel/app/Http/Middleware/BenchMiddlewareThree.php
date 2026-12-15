<?php

declare(strict_types=1);

namespace App\Http\Middleware;

final class BenchMiddlewareThree extends BenchHeader
{
    protected const HEADER = 'x-bench-mw-3';
}
