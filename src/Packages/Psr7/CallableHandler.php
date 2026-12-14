<?php

declare(strict_types=1);

namespace Stride\Packages\Psr7;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** A plain PSR-15 handler over a closure, for manual pipeline composition. */
final class CallableHandler implements RequestHandlerInterface
{
    /** @param Closure(ServerRequestInterface): ResponseInterface $handler */
    public function __construct(private readonly Closure $handler) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return ($this->handler)($request);
    }
}
