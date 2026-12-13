<?php

declare(strict_types=1);

namespace App\Http;

use Stride\Config\Config;
use Stride\Http\DefaultExceptionHandler;
use Stride\Http\ExceptionHandler;
use Stride\Http\Request;
use Stride\Http\Response;
use Throwable;

final class JsonErrors implements ExceptionHandler
{
    public function __construct(private readonly Config $config) {}

    public function render(Throwable $error, Request $request): Response
    {
        $debug = $this->config->get('debug', false) === true;

        return (new DefaultExceptionHandler($debug))->render($error, $request);
    }
}
