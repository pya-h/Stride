<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Stride\Config\Config;
use Stride\Http\HttpException;
use Stride\Http\MiddlewareInterface;
use Stride\Http\Request;
use Stride\Http\Response;

final class RequireApiKey implements MiddlewareInterface
{
    public function __construct(private readonly Config $config) {}

    public function handle(Request $request, Closure $next): Response
    {
        $expected = $this->config->string('api.key', 'dev-key');
        $given = $request->header('x-api-key') ?? '';

        if (!hash_equals($expected, $given)) {
            throw new HttpException(401, 'Invalid API key.', 'invalid_api_key');
        }

        return $next($request);
    }
}
