<?php

declare(strict_types=1);

namespace Example\Tasks\Http;

use Closure;
use Stride\Config\Config;
use Stride\Http\HttpException;
use Stride\Http\MiddlewareInterface;
use Stride\Http\Request;
use Stride\Http\Response;

final class RequireToken implements MiddlewareInterface
{
    public function __construct(private readonly Config $config) {}

    public function handle(Request $request, Closure $next): Response
    {
        $expected = 'Bearer ' . $this->config->string('api.token', 'dev-token');

        if (!hash_equals($expected, $request->header('authorization') ?? '')) {
            throw new HttpException(401, 'Invalid token.', 'invalid_token');
        }

        return $next($request);
    }
}
