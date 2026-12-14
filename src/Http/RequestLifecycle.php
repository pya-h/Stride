<?php

declare(strict_types=1);

namespace Stride\Http;

/**
 * A request-scoped provider may implement this to receive the current
 * request right after construction, once per request. The generated scope
 * getter calls it before the instance is handed to middleware or handlers,
 * so providers that do not declare a `Request` constructor dependency can
 * still key their per-request state off the request.
 */
interface RequestLifecycle
{
    public function onRequest(Request $request): void;
}
