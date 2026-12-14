<?php

declare(strict_types=1);

namespace Stride\Packages\Psr7;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Stride\Application;

/** A compiled Stride app as a PSR-15 request handler. */
final class StrideHandler implements RequestHandlerInterface
{
    public function __construct(private readonly Application $app) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return Psr7Converter::toResponse($this->app->handle(Psr7Converter::fromServerRequest($request)));
    }
}
