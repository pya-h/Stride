<?php

declare(strict_types=1);

namespace Stride\Packages\Psr7;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface as PsrMiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Stride\Http\MiddlewareInterface;
use Stride\Http\Request;
use Stride\Http\Response;

/** A Stride middleware inside a PSR-15 pipeline. */
final class StrideMiddlewareAdapter implements PsrMiddlewareInterface
{
    public function __construct(private readonly MiddlewareInterface $middleware) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $next = static fn (Request $strideRequest): Response => Psr7Converter::fromResponse(
            $handler->handle(Psr7Converter::toServerRequest($strideRequest)),
        );

        return Psr7Converter::toResponse(
            $this->middleware->handle(Psr7Converter::fromServerRequest($request), $next),
        );
    }
}
