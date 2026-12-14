<?php

declare(strict_types=1);

namespace Stride\Tests\Integration;

use Stride\Application;
use Stride\Http\Request;
use Stride\Http\Response;
use Stride\Packages\Cors\CorsMiddleware;
use Stride\Testing\TestClient;

use function Stride\Tests\assertFalse;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertTrue;
use function Stride\Tests\buildProject;
use function Stride\Tests\test;

/** @param array<string, string> $headers */
function corsRequest(string $method, array $headers = []): Request
{
    return new Request($method, '/data', [], $headers);
}

test('cors leaves requests without an origin untouched', function (): void {
    $middleware = new CorsMiddleware();
    $response = $middleware->handle(corsRequest('GET'), static fn (Request $request): Response => Response::text('next'));

    assertSame('next', $response->body);
    assertFalse(isset($response->headers['access-control-allow-origin']));
});

test('cors answers actual requests for allowed origins only', function (): void {
    $next = static fn (Request $request): Response => Response::text('next');

    $wildcard = (new CorsMiddleware())->handle(corsRequest('GET', ['origin' => 'https://a.test']), $next);
    assertSame('*', $wildcard->headers['access-control-allow-origin']);
    assertFalse(isset($wildcard->headers['access-control-allow-credentials']));

    $specific = new CorsMiddleware(allowedOrigins: ['https://a.test'], exposedHeaders: ['X-Total']);
    $allowed = $specific->handle(corsRequest('GET', ['origin' => 'https://a.test']), $next);
    assertSame('https://a.test', $allowed->headers['access-control-allow-origin']);
    assertSame('X-Total', $allowed->headers['access-control-expose-headers']);
    assertSame('Origin', $allowed->headers['vary']);

    $denied = $specific->handle(corsRequest('GET', ['origin' => 'https://evil.test']), $next);
    assertSame('next', $denied->body, 'actual requests still run; the browser enforces the block');
    assertFalse(isset($denied->headers['access-control-allow-origin']));

    $credentialed = (new CorsMiddleware(allowCredentials: true))
        ->handle(corsRequest('GET', ['origin' => 'https://a.test']), $next);
    assertSame('https://a.test', $credentialed->headers['access-control-allow-origin'], 'wildcard must reflect with credentials');
    assertSame('true', $credentialed->headers['access-control-allow-credentials']);
});

test('cors merges vary instead of replacing it', function (): void {
    $middleware = new CorsMiddleware();
    $response = $middleware->handle(
        corsRequest('GET', ['origin' => 'https://a.test']),
        static fn (Request $request): Response => new Response(200, ['vary' => 'Accept-Language'], 'x'),
    );

    assertSame('Accept-Language, Origin', $response->headers['vary']);
});

test('cors preflight answers without calling next', function (): void {
    $called = false;
    $next = static function (Request $request) use (&$called): Response {
        $called = true;

        return Response::text('next');
    };

    $response = (new CorsMiddleware())->handle(corsRequest('OPTIONS', [
        'origin' => 'https://a.test',
        'access-control-request-method' => 'POST',
    ]), $next);

    assertFalse($called);
    assertSame(204, $response->status);
    assertSame('*', $response->headers['access-control-allow-origin']);
    assertTrue(str_contains($response->headers['access-control-allow-methods'], 'POST'));
    assertSame('*', $response->headers['access-control-allow-headers']);
    assertSame('86400', $response->headers['access-control-max-age']);
    assertTrue(str_contains($response->headers['vary'], 'Access-Control-Request-Method'));
});

test('cors preflight echoes requested headers with credentials and rejects bad ones', function (): void {
    $next = static fn (Request $request): Response => Response::text('next');

    $credentialed = (new CorsMiddleware(allowCredentials: true))->handle(corsRequest('OPTIONS', [
        'origin' => 'https://a.test',
        'access-control-request-method' => 'PUT',
        'access-control-request-headers' => 'x-custom, content-type',
    ]), $next);
    assertSame('https://a.test', $credentialed->headers['access-control-allow-origin']);
    assertSame('x-custom, content-type', $credentialed->headers['access-control-allow-headers']);

    $called = false;
    $tracking = static function (Request $request) use (&$called): Response {
        $called = true;

        return Response::text('next');
    };
    $badOrigin = (new CorsMiddleware(allowedOrigins: ['https://ok.test']))->handle(corsRequest('OPTIONS', [
        'origin' => 'https://evil.test',
        'access-control-request-method' => 'GET',
    ]), $tracking);
    assertFalse($called);
    assertSame(204, $badOrigin->status);
    assertFalse(isset($badOrigin->headers['access-control-allow-origin']));

    $badMethod = (new CorsMiddleware(allowedMethods: ['GET']))->handle(corsRequest('OPTIONS', [
        'origin' => 'https://a.test',
        'access-control-request-method' => 'DELETE',
    ]), $tracking);
    assertFalse(isset($badMethod->headers['access-control-allow-origin']));
});

test('cors works as compiled global middleware', function (): void {
    [$root, $result] = buildProject('cors-app', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(providers: [\Stride\Packages\Cors\CorsMiddleware::class], controllers: [C::class])]
final class AppModule
{
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('')]
final class C
{
    #[Get('/data')]
    public function data(): array
    {
        return ['ok' => true];
    }
}
PHP,
    ], ['middleware' => ['Stride\\Packages\\Cors\\CorsMiddleware']]);

    $client = new TestClient(Application::create($result->graph->appModule, root: $root));

    $actual = $client->get('/data', ['origin' => 'https://a.test']);
    assertSame(200, $actual->status);
    assertSame('*', $actual->headers['access-control-allow-origin']);

    $preflight = $client->options('/data', [
        'origin' => 'https://a.test',
        'access-control-request-method' => 'GET',
    ]);
    assertSame(204, $preflight->status);
    assertSame('*', $preflight->headers['access-control-allow-origin']);
});
