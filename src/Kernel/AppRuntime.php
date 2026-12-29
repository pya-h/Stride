<?php

declare(strict_types=1);

namespace Stride\Kernel;

use Stride\Http\HttpException;
use Stride\Http\Request;
use Stride\Http\Response;
use Stride\Validation\Enums;
use Stride\Validation\Ints;
use Stride\Validation\ValidationException;
use Throwable;

abstract class AppRuntime
{
    public function eventBus(): ?\Stride\Events\EventBus
    {
        return null;
    }

    public function commandBus(): ?\Stride\Events\CommandBus
    {
        return null;
    }

    public function queryBus(): ?\Stride\Events\QueryBus
    {
        return null;
    }

    /** @internal queue workers resolve build-validated handler dependencies here. */
    public function resolveService(string $id): object
    {
        throw new \InvalidArgumentException('Service is not available in the compiled application: ' . $id);
    }

    /** @return list<\Stride\Scheduler\ScheduleTask> */
    public function scheduledTasks(): array
    {
        return [];
    }

    /** @param array<string, string|null> $params */
    abstract public function dispatch(int $route, Request $request, array $params): Response;

    abstract public function router(): Router;

    /** @return list<\Stride\Http\MiddlewareInterface> */
    abstract public function globalMiddleware(): array;

    abstract public function exceptionHandler(): ?\Stride\Http\ExceptionHandler;

    /** @param class-string<\BackedEnum>|null $enum */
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

        if ($enum !== null) {
            if (!is_string($value) && !is_int($value)) {
                throw new ValidationException([$name => ['enum']]);
            }
            $converted = $this->enumValue($value, $enum);
            if ($converted === null) {
                throw new ValidationException([$name => ['enum']]);
            }

            return $converted;
        }

        if ($type === 'string') {
            if (!is_string($value)) {
                throw new ValidationException([$name => ['string']]);
            }

            return $value;
        }

        if ($type === 'int') {
            $number = is_string($value) ? Ints::parse($value) : null;
            if ($number === null) {
                throw new ValidationException([$name => ['int']]);
            }

            return $number;
        }

        if ($type === 'float') {
            if (!is_string($value) || !is_numeric($value) || !is_finite((float) $value)) {
                throw new ValidationException([$name => ['float']]);
            }

            return (float) $value;
        }

        if ($type === 'bool') {
            if (!is_string($value)) {
                throw new ValidationException([$name => ['bool']]);
            }
            $converted = match (strtolower($value)) {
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

    protected function headerValue(Request $request, string $name, bool $nullable, mixed $default = null, bool $hasDefault = false): mixed
    {
        $value = $request->header($name);
        if ($value === null) {
            if ($hasDefault) {
                return $default;
            }
            if (!$nullable) {
                throw new ValidationException([strtolower($name) => ['required']]);
            }
        }

        return $value;
    }

    /**
     * @template T of \BackedEnum
     * @param class-string<T> $enum
     * @return T|null
     */
    protected function enumValue(int|string $value, string $enum): ?\BackedEnum
    {
        return Enums::from($value, $enum);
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

        $response = Response::json($value, $status);

        return $contentType === null ? $response : $response->withHeader('content-type', $contentType);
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

    /**
     * Strong ETag for a buffered GET/HEAD response (opt-in via
     * `#[Cache(etag: true)]`, generated per route). A matching
     * `If-None-Match` — exact, weak (`W/` prefix), list, or `*` — answers
     * 304 with no body; anything else returns the response with an `ETag`.
     * Hashing is skipped entirely when the route did not opt in.
     */
    protected function conditionalGet(Request $request, Response $response): Response
    {
        $method = strtoupper($request->method);
        if (($method !== 'GET' && $method !== 'HEAD') || $response->stream !== null || isset($response->headers['etag'])) {
            return $response;
        }

        $etag = '"' . hash('sha256', $response->body) . '"';
        $response = $response->withHeader('etag', $etag);

        $ifNoneMatch = $request->header('if-none-match');
        if ($ifNoneMatch === null) {
            return $response;
        }

        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || $candidate === $etag || $candidate === 'W/' . $etag) {
                $headers = $response->headers;
                unset($headers['content-length']);

                return new Response(304, $headers);
            }
        }

        return $response;
    }
}
