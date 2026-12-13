<?php

declare(strict_types=1);

namespace Stride\Http;

use Stride\Validation\ValidationException;
use Throwable;

final class DefaultExceptionHandler implements ExceptionHandler
{
    public function __construct(private readonly bool $debug = false) {}

    public function render(Throwable $error, Request $request): Response
    {
        if ($error instanceof ValidationException) {
            return Response::json([
                'error' => [
                    'code' => 'validation_failed',
                    'message' => 'The given data was invalid.',
                    'details' => $error->errors,
                ],
            ], 422);
        }

        if ($error instanceof HttpException) {
            $response = Response::json([
                'error' => [
                    'code' => $error->errorCode,
                    'message' => $error->getMessage(),
                ],
            ], $error->status);

            return $error->headers === [] ? $response : $response->withHeaders($error->headers);
        }

        $errorBody = [
            'code' => 'internal_error',
            'message' => 'Internal server error.',
        ];
        if ($this->debug) {
            $errorBody['exception'] = $error::class;
            $errorBody['location'] = $error->getFile() . ':' . $error->getLine();
        }

        return Response::json(['error' => $errorBody], 500);
    }
}
