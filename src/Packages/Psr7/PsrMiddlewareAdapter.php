<?php

declare(strict_types=1);

namespace Stride\Packages\Psr7;

use Closure;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface as PsrMiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Stride\Http\MiddlewareInterface;
use Stride\Http\Request;
use Stride\Http\Response;

/**
 * A PSR-15 middleware inside a Stride pipeline. Construct it manually (the
 * compiler builds middleware with no arguments, so a PSR middleware object
 * cannot come from DI) and pass it anywhere a Stride middleware is accepted.
 */
final class PsrMiddlewareAdapter implements MiddlewareInterface
{
    public function __construct(private readonly PsrMiddlewareInterface $middleware) {}

    public function handle(Request $request, Closure $next): Response
    {
        $handler = new class ($next) implements RequestHandlerInterface {
            public function __construct(private readonly Closure $next) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return Psr7Converter::toResponse(($this->next)(Psr7Converter::fromServerRequest($request)));
            }
        };

        return Psr7Converter::fromResponse($this->middleware->process(Psr7Converter::toServerRequest($request), $handler));
    }
}
