<?php

declare(strict_types=1);

namespace Example\Lifecycle\Http;

use Stride\Attributes\Provider;
use Stride\Http\Request;
use Stride\Http\RequestLifecycle;

/**
 * Request-scoped: one instance per request, memoized for the whole request.
 * The lifecycle hook receives the Request even though the constructor does
 * not depend on it.
 */
#[Provider(scope: 'request')]
final class RequestContext implements RequestLifecycle
{
    public static int $builds = 0;

    public readonly int $serial;

    public string $requestId = 'none';

    public function __construct()
    {
        $this->serial = ++self::$builds;
    }

    public function onRequest(Request $request): void
    {
        $this->requestId = $request->header('x-request-id') ?? 'none';
    }
}
