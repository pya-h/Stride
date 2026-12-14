<?php

declare(strict_types=1);

namespace Example\Lifecycle\Http;

use Closure;
use Stride\Http\MiddlewareInterface;
use Stride\Http\Request;
use Stride\Http\Response;

/**
 * Route middleware may inject request-scoped providers: the generated
 * pipeline builds it inside the request scope, so it shares the very same
 * instance as the handler.
 */
final class AuditMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly RequestContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request)->withHeaders([
            'x-audit-serial' => (string) $this->context->serial,
            'x-audit-request' => $this->context->requestId,
        ]);
    }
}
