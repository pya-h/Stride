<?php

declare(strict_types=1);

namespace Stride\Kernel;

use Stride\Http\HttpException;
use Stride\Http\Request;
use Stride\Http\Response;
use Stride\Validation\ValidationException;
use Throwable;

abstract class AppRuntime
{
    protected function queryValue(
        Request $request,
        string $name,
        string $type,
        mixed $default,
        bool $hasDefault,
        ?string $enum = null,
    ): mixed {
        if (!array_key_exists($name, $request->query)) {
            if ($hasDefault) {
                return $default;
            }

            throw new ValidationException([$name => ['required']]);
        }

        $value = $request->query[$name];
        if (!is_scalar($value)) {
            throw new ValidationException([$name => ['scalar']]);
        }

        if ($enum !== null) {
            $converted = $this->enumValue(is_string($value) ? $value : (string) $value, $enum);
            if ($converted === null) {
                throw new ValidationException([$name => ['enum']]);
            }

            return $converted;
        }

        if ($type === 'string') {
            return (string) $value;
        }

        if ($type === 'int') {
            if (preg_match('/^-?\d+$/', (string) $value) !== 1) {
                throw new ValidationException([$name => ['int']]);
            }

            return (int) $value;
        }

        if ($type === 'float') {
            if (!is_numeric((string) $value)) {
                throw new ValidationException([$name => ['float']]);
            }

            return (float) $value;
        }

        if ($type === 'bool') {
            $converted = match (strtolower((string) $value)) {
                '1', 'true', 'on', 'yes' => true,
                '0', 'false', 'off', 'no' => false,
                default => null,
            };
            if ($converted === null) {
                throw new ValidationException([$name => ['bool']]);
            }

            return $converted;
        }

        return $value;
    }

    protected function headerValue(Request $request, string $name, bool $nullable): ?string
    {
        $value = $request->header($name);
        if ($value === null && !$nullable) {
            throw new ValidationException([strtolower($name) => ['required']]);
        }

        return $value;
    }

    /** @template T of \BackedEnum @param class-string<T> $enum @return T|null */
    protected function enumValue(int|string $value, string $enum): ?\BackedEnum
    {
        try {
            $converted = $enum::tryFrom(is_int($value) ? $value : (string) $value);
        } catch (Throwable) {
            $converted = null;
        }

        if ($converted === null && is_numeric((string) $value)) {
            try {
                $converted = $enum::tryFrom((int) $value);
            } catch (Throwable) {
                $converted = null;
            }
        }

        return $converted;
    }

    protected function toResponse(mixed $value, int $status, ?string $contentType = null): Response
    {
        if ($value instanceof Response) {
            return $value;
        }
        if ($status === 204) {
            return Response::empty(204);
        }
        if ($value === null) {
            return Response::empty($status === 200 ? 204 : $status);
        }
        if (is_string($value)) {
            if ($contentType !== null) {
                return new Response($status, ['content-type' => $contentType], $value);
            }

            return Response::text($value, $status);
        }

        return Response::json($value, $status);
    }

    protected function mappedError(Throwable $error, int $status, string $code, ?string $message): Response
    {
        $publicMessage = $message;
        if ($publicMessage === null) {
            $publicMessage = $error instanceof HttpException ? $error->getMessage() : 'Request failed.';
        }

        return Response::json([
            'error' => [
                'code' => $code,
                'message' => $publicMessage,
            ],
        ], $status);
    }

    /** @param array<string, string> $headers */
    protected function applyHeaders(Response $response, array $headers): Response
    {
        return $headers === [] ? $response : $response->withHeaders($headers);
    }
}
