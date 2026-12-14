<?php

declare(strict_types=1);

namespace Example\Lifecycle;

use Example\Lifecycle\Http\AuditMiddleware;
use Example\Lifecycle\Http\RequestContext;
use Stride\Attributes\Controller;
use Stride\Attributes\Deprecated;
use Stride\Attributes\Get;
use Stride\Attributes\Middleware;
use Stride\Attributes\Version;

#[Controller('/api')]
final class LifecycleController
{
    /** Middleware and handler share one scoped RequestContext instance. */
    #[Get('/context')]
    #[Middleware(AuditMiddleware::class)]
    public function context(RequestContext $context): array
    {
        return ['requestId' => $context->requestId, 'serial' => $context->serial];
    }

    /** No route middleware: a fresh scoped instance, but only from handler parameters. */
    #[Get('/plain')]
    public function plain(RequestContext $context): array
    {
        return ['requestId' => $context->requestId, 'serial' => $context->serial];
    }

    /** #[Version] prefixes the path: this route is /v1/api/info. */
    #[Get('/info')]
    #[Version('v1')]
    public function info(): array
    {
        return ['version' => 1];
    }

    /** #[Deprecated] adds Deprecation and Link headers to the response. */
    #[Get('/legacy')]
    #[Deprecated(replacedBy: '/api/context')]
    public function legacy(): array
    {
        return ['legacy' => true];
    }
}
