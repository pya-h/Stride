<?php

declare(strict_types=1);

namespace Stride\Tests\Integration;

use App\AppModule;
use Closure;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use GuzzleHttp\Psr7\ServerRequest as GuzzleServerRequest;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface as PsrMiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Stride\Application;
use Stride\Http\MiddlewareInterface;
use Stride\Http\Request;
use Stride\Http\Response;
use Stride\Packages\Psr7\CallableHandler;
use Stride\Packages\Psr7\Psr7Converter;
use Stride\Packages\Psr7\PsrMiddlewareAdapter;
use Stride\Packages\Psr7\StrideHandler;
use Stride\Packages\Psr7\StrideMiddlewareAdapter;

use function Stride\Tests\assertSame;
use function Stride\Tests\buildSkeleton;
use function Stride\Tests\test;

function psrAvailable(): bool
{
    // the plain test runner boots without Composer; load the dev autoloader
    // when dependencies are installed so these tests really execute in CI
    if (!class_exists(GuzzleServerRequest::class)) {
        $vendor = \Stride\Tests\repositoryRoot() . '/vendor/autoload.php';
        if (is_file($vendor)) {
            require_once $vendor;
        }
    }

    return class_exists(GuzzleServerRequest::class) && interface_exists(ServerRequestInterface::class);
}

test('psr7 conversion carries method, uri, headers, query and body', function (): void {
    if (!psrAvailable()) {
        return;
    }

    $stride = new Request(
        method: 'POST',
        path: '/users/me',
        query: ['q' => 'ada', 'tags' => ['a', 'b']],
        headers: ['content-type' => 'application/json', 'x-test' => 'yes'],
        body: '{"a":1}',
        params: ['id' => '7'],
        remoteIp: '10.0.0.9',
    );
    $psr = Psr7Converter::toServerRequest($stride);

    assertSame('POST', $psr->getMethod());
    assertSame('/users/me', $psr->getUri()->getPath());
    assertSame(['q' => 'ada', 'tags' => ['a', 'b']], $psr->getQueryParams());
    assertSame('application/json', $psr->getHeaderLine('Content-Type'));
    assertSame('{"a":1}', (string) $psr->getBody());
    assertSame(['id' => '7'], $psr->getAttribute('params'));
    assertSame('10.0.0.9', $psr->getServerParams()['REMOTE_ADDR']);

    $roundTrip = Psr7Converter::fromServerRequest($psr);
    assertSame('POST', $roundTrip->method);
    assertSame('/users/me', $roundTrip->path);
    assertSame(['q' => 'ada', 'tags' => ['a', 'b']], $roundTrip->query);
    assertSame('{"a":1}', $roundTrip->body);
    assertSame(['id' => '7'], $roundTrip->params);
    assertSame('10.0.0.9', $roundTrip->remoteIp);
});

test('psr7 response conversion joins multi-value headers once', function (): void {
    if (!psrAvailable()) {
        return;
    }

    $psr = Psr7Converter::toResponse(Response::json(['ok' => true], 201)->withHeader('x-a', '1'));
    assertSame(201, $psr->getStatusCode());
    assertSame('1', $psr->getHeaderLine('x-a'));
    assertSame('{"ok":true}', (string) $psr->getBody());

    $guzzle = new GuzzleResponse(202, ['X-Multi' => ['one', 'two']], Utils::streamFor('made'));
    $stride = Psr7Converter::fromResponse($guzzle);
    assertSame(202, $stride->status);
    assertSame('one, two', $stride->headers['x-multi']);
    assertSame('made', $stride->body);
    assertSame('made', (string) $guzzle->getBody(), 'the source stream stays readable after conversion');
});

test('a compiled app works as a PSR-15 handler', function (): void {
    if (!psrAvailable()) {
        return;
    }

    $handler = new StrideHandler(Application::create(AppModule::class, root: buildSkeleton()));
    $response = $handler->handle(new GuzzleServerRequest('GET', 'http://example.test/health'));

    assertSame(200, $response->getStatusCode());
    assertSame('{"status":"ok"}', (string) $response->getBody());
});

test('psr and stride middleware adapt in both directions', function (): void {
    if (!psrAvailable()) {
        return;
    }

    $psrMiddleware = new class () implements PsrMiddlewareInterface {
        public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
        {
            return $handler->handle($request)->withHeader('x-psr', 'yes');
        }
    };
    $adapter = new PsrMiddlewareAdapter($psrMiddleware);
    $response = $adapter->handle(
        new Request('GET', '/'),
        static fn (Request $request): Response => Response::text('inner'),
    );
    assertSame('inner', $response->body);
    assertSame('yes', $response->headers['x-psr']);

    $strideMiddleware = new class () implements MiddlewareInterface {
        public function handle(Request $request, Closure $next): Response
        {
            return $next($request)->withHeader('x-stride', 'yes');
        }
    };
    $reverse = new StrideMiddlewareAdapter($strideMiddleware);
    $psrResponse = $reverse->process(
        new GuzzleServerRequest('GET', 'http://example.test/'),
        new CallableHandler(static fn (ServerRequestInterface $request): ResponseInterface => new GuzzleResponse(200, [], Utils::streamFor('core'))),
    );
    assertSame('yes', $psrResponse->getHeaderLine('x-stride'));
    assertSame('core', (string) $psrResponse->getBody());
});
