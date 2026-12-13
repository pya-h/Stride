<?php

declare(strict_types=1);

namespace Stride\Kernel;

use Stride\Http\ExceptionHandler;
use Stride\Http\Request;
use Stride\Http\Response;
use Throwable;

final class Kernel
{
    public function __construct(
        private readonly AppRuntime $app,
        private readonly Router $router,
        private readonly ExceptionHandler $exceptionHandler,
    ) {}

    public function dispatch(Request $request): Response
    {
        try {
            if ($request->method === 'OPTIONS') {
                $allow = $this->router->allow($request->path);

                return $allow === []
                    ? $this->render(new \Stride\Http\HttpException(404, 'Not found.', 'not_found'), $request)
                    : Response::empty(204)->withHeader('Allow', implode(', ', $allow));
            }

            $match = $this->router->match($request->method, $request->path);
            $request->params = $match['params'];
            $response = $this->app->dispatch($match['route'], $request, $match['params']);

            if ($request->method === 'HEAD') {
                $response = new Response($response->status, $response->headers, '');
            }

            return $response;
        } catch (Throwable $error) {
            return $this->render($error, $request);
        }
    }

    private function render(Throwable $error, Request $request): Response
    {
        try {
            return $this->exceptionHandler->render($error, $request);
        } catch (Throwable) {
            return Response::json([
                'error' => [
                    'code' => 'internal_error',
                    'message' => 'Internal server error.',
                ],
            ], 500);
        }
    }

    public function renderError(Throwable $error, Request $request): Response
    {
        return $this->render($error, $request);
    }
}
