<?php

declare(strict_types=1);

namespace Stride\Packages\Cors;

use Closure;
use InvalidArgumentException;
use Stride\Http\MiddlewareInterface;
use Stride\Http\Request;
use Stride\Http\Response;

/**
 * CORS (actual and preflight) as middleware. Register it as a *global*
 * middleware (`'middleware' => [CorsMiddleware::class]` in config) when
 * preflight matters: the kernel answers OPTIONS itself before route
 * pipelines run, so route middleware only ever sees actual requests.
 *
 * Defaults are permissive for APIs: any origin, the common methods and
 * headers, no credentials, one day preflight cache. With credentials a
 * wildcard origin is reflected back instead of `*`, because browsers reject
 * `Access-Control-Allow-Origin: *` on credentialed requests. A disallowed
 * origin gets no CORS headers (actual requests still run; preflight answers
 * an empty 204) and the browser enforces the block.
 */
final class CorsMiddleware implements MiddlewareInterface
{
    /**
     * @param list<string> $allowedOrigins Exact origins, or `*` for any.
     * @param list<string> $allowedMethods Methods allowed by preflight.
     * @param list<string> $allowedHeaders Headers allowed by preflight, or `*`.
     * @param list<string> $exposedHeaders Response headers exposed to scripts.
     */
    public function __construct(
        private readonly array $allowedOrigins = ['*'],
        private readonly array $allowedMethods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'],
        private readonly array $allowedHeaders = ['*'],
        private readonly array $exposedHeaders = [],
        private readonly bool $allowCredentials = false,
        private readonly int $maxAge = 86_400,
    ) {
        if ($this->maxAge < 0) {
            throw new InvalidArgumentException('CORS max age must not be negative.');
        }
        foreach ([$this->allowedOrigins, $this->allowedMethods, $this->allowedHeaders, $this->exposedHeaders] as $values) {
            foreach ($values as $value) {
                if (!is_string($value) || $value === '') {
                    throw new InvalidArgumentException('CORS configuration values must be non-empty strings.');
                }
            }
        }
    }

    public function handle(Request $request, Closure $next): Response
    {
        $origin = $request->header('origin');
        if ($origin === null || $origin === '') {
            return $next($request);
        }

        $allowedOrigin = $this->allowedOriginFor($origin);
        if ($this->isPreflight($request)) {
            return $this->preflight($request, $allowedOrigin);
        }

        $response = $next($request);
        if ($allowedOrigin === null) {
            return $response;
        }

        $headers = ['access-control-allow-origin' => $allowedOrigin];
        if ($this->allowCredentials) {
            $headers['access-control-allow-credentials'] = 'true';
        }
        if ($this->exposedHeaders !== []) {
            $headers['access-control-expose-headers'] = implode(', ', $this->exposedHeaders);
        }

        return $this->withVary($response->withHeaders($headers), 'Origin');
    }

    private function isPreflight(Request $request): bool
    {
        return strtoupper($request->method) === 'OPTIONS'
            && $request->header('access-control-request-method') !== null;
    }

    private function preflight(Request $request, ?string $allowedOrigin): Response
    {
        $requestedMethod = strtoupper((string) $request->header('access-control-request-method'));
        $methods = array_map(static fn (string $method): string => strtoupper($method), $this->allowedMethods);
        if ($allowedOrigin === null || !in_array($requestedMethod, $methods, true)) {
            return Response::empty(204);
        }

        $headers = [
            'access-control-allow-origin' => $allowedOrigin,
            'access-control-allow-methods' => implode(', ', $this->allowedMethods),
            'access-control-max-age' => (string) $this->maxAge,
            'vary' => 'Origin, Access-Control-Request-Method, Access-Control-Request-Headers',
        ];

        $allowedHeaders = $this->allowedHeadersFor($request);
        if ($allowedHeaders !== '') {
            $headers['access-control-allow-headers'] = $allowedHeaders;
        }
        if ($this->allowCredentials) {
            $headers['access-control-allow-credentials'] = 'true';
        }

        return Response::empty(204)->withHeaders($headers);
    }

    private function allowedOriginFor(string $origin): ?string
    {
        if (in_array('*', $this->allowedOrigins, true)) {
            return $this->allowCredentials ? $origin : '*';
        }

        return in_array($origin, $this->allowedOrigins, true) ? $origin : null;
    }

    private function allowedHeadersFor(Request $request): string
    {
        if (!in_array('*', $this->allowedHeaders, true)) {
            return implode(', ', $this->allowedHeaders);
        }
        if (!$this->allowCredentials) {
            return '*';
        }

        return (string) ($request->header('access-control-request-headers') ?? '');
    }

    private function withVary(Response $response, string $value): Response
    {
        $existing = $response->headers['vary'] ?? null;
        if ($existing === null || $existing === '') {
            return $response->withHeader('vary', $value);
        }

        foreach (explode(',', $existing) as $token) {
            if (strcasecmp(trim($token), $value) === 0) {
                return $response;
            }
        }

        return $response->withHeader('vary', $existing . ', ' . $value);
    }
}
