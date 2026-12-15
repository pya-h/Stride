<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

abstract class BenchHeader
{
    protected const HEADER = 'x-bench-mw';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set(static::HEADER, '1');

        return $response;
    }
}
