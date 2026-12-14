<?php

declare(strict_types=1);

namespace Bench\Stride\Http;

use Closure;
use Stride\Http\MiddlewareInterface;
use Stride\Http\Request;
use Stride\Http\Response;

final class RouteMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request)->withHeader('x-bench-mw-4', '1');
    }
}
