<?php

declare(strict_types=1);

namespace Stride\Tests\Integration;

use Stride\Application;
use Stride\Testing\TestClient;

use function Stride\Tests\assertContains;
use function Stride\Tests\assertFalse;
use function Stride\Tests\assertNotContains;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertTrue;
use function Stride\Tests\buildProject;
use function Stride\Tests\test;

/** @return array<string, string> */
function featureFiles(): array
{
    return [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(
    providers: [Heavy::class, RequestCounter::class],
    controllers: [C::class],
)]
final class AppModule
{
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Body;
use Stride\Attributes\Cache;
use Stride\Attributes\Controller;
use Stride\Attributes\Deprecated;
use Stride\Attributes\Get;
use Stride\Attributes\Name;
use Stride\Attributes\Post;
use Stride\Attributes\Response;
use Stride\Attributes\Version;
use Stride\Http\Response as HttpResponse;
use Stride\Http\Urls;

#[Controller('')]
final class C
{
    public function __construct(private readonly Urls $urls) {}

    #[Get('/optional/{page:int=1}')]
    public function optional(int $page = 1): array
    {
        return ['page' => $page];
    }

    #[Get('/range/{id:int(min=2,max=9)}')]
    public function range(int $id): array
    {
        return ['id' => $id];
    }

    #[Get('/status')]
    public function status(Status $status): array
    {
        return ['status' => $status->value];
    }

    #[Get('/cached')]
    #[Cache(maxAge: 60, public: true)]
    public function cached(): array
    {
        return ['cached' => true];
    }

    #[Get('/deprecated')]
    #[Deprecated(replacedBy: '/v2/deprecated')]
    public function deprecated(): array
    {
        return ['deprecated' => true];
    }

    #[Get('/version')]
    #[Version('v1')]
    #[Name('version')]
    public function versioned(): array
    {
        return ['version' => 'v1'];
    }

    #[Get('/url')]
    public function url(): array
    {
        return ['url' => $this->urls->to('version')];
    }

    #[Get('/serialize')]
    #[Response(200, UserDto::class)]
    public function serialize(): array
    {
        return ['id' => 1, 'name' => 'Ada', 'secret' => 'hidden'];
    }

    #[Get('/boom')]
    public function boom(): array
    {
        throw new \RuntimeException('do not leak this');
    }

    #[Get('/stream')]
    public function stream(): HttpResponse
    {
        return HttpResponse::stream(['chunk1-', 'chunk2-', 'chunk3']);
    }

    #[Get('/events')]
    public function events(): HttpResponse
    {
        return HttpResponse::sse(['hello', ['event' => 'tick', 'id' => '7', 'retry' => 250, 'data' => "one\ntwo"]]);
    }

    #[Get('/download')]
    public function download(): HttpResponse
    {
        return HttpResponse::streamFile(dirname(__DIR__) . '/data.txt', chunkSize: 3);
    }

    #[Get('/tagged')]
    #[Cache(maxAge: 60, public: true, etag: true)]
    public function tagged(): array
    {
        return ['v' => 1];
    }

    #[Post('/tagged')]
    #[Cache(etag: true)]
    public function taggedPost(): array
    {
        return ['v' => 2];
    }

    #[Get('/lazy')]
    public function lazy(RequestCounter $counter): array
    {
        return ['builds' => Heavy::$builds, 'seen' => $counter->heavy->value()];
    }

    #[Get('/search')]
    public function search(SearchDto $query): array
    {
        return ['q' => $query->q, 'page' => $query->page, 'limit' => $query->limit];
    }

    #[Get('/tree/{id:int}')]
    public function tree(int $id): array
    {
        return ['route' => 'show', 'id' => $id];
    }

    #[Get('/tree/{id:int}/link')]
    public function treeLink(int $id): array
    {
        return ['route' => 'link', 'id' => $id];
    }

    #[Post('/enum-body')]
    public function enumBody(#[Body] StatusDto $dto): array
    {
        return ['status' => $dto->status->value, 'tag' => $dto->tag];
    }
}
PHP,
        'data.txt' => "file-body\nline2\n",
        'app/StatusDto.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Validation\Attributes\In;

final readonly class StatusDto
{
    public function __construct(
        public Status $status,
        #[In(['a', 'b'])]
        public string $tag = 'a',
    ) {}
}
PHP,
        'app/Status.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

enum Status: string
{
    case Active = 'active';
    case Disabled = 'disabled';
}
PHP,
        'app/Heavy.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Provider;

#[Provider(lazy: true)]
final class Heavy
{
    public static int $builds = 0;

    public function __construct()
    {
        self::$builds++;
    }

    public function value(): string
    {
        return 'heavy';
    }
}
PHP,
        'app/RequestCounter.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Provider;

#[Provider(scope: 'request')]
final class RequestCounter
{
    public function __construct(public readonly Heavy $heavy) {}
}
PHP,
        'app/UserDto.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

final readonly class UserDto
{
    public function __construct(
        public int $id,
        public string $name,
    ) {
    }
}
PHP,
        'app/SearchDto.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Validation\Attributes\Max;
use Stride\Validation\Attributes\Min;

final readonly class SearchDto
{
    public function __construct(
        public string $q = 'all',
        public int $page = 1,
        #[Min(1), Max(50)]
        public int $limit = 10,
    ) {
    }
}
PHP,
    ];
}

/**
 * @return array{\Stride\Testing\TestClient, string}
 */
function featureClient(bool $debug = false): array
{
    [$root, $result] = buildProject('features-' . ($debug ? 'debug' : 'prod'), featureFiles(), ['debug' => $debug]);

    return [new TestClient(Application::create($result->graph->appModule, root: $root)), $root];
}

test('optional route parameters fall back to their declared default', function (): void {
    [$client] = featureClient();

    assertSame(['page' => 1], json_decode($client->get('/optional')->body, true));
    assertSame(['page' => 4], json_decode($client->get('/optional/4')->body, true));
});

test('int route constraints reject out-of-range values with 404', function (): void {
    [$client] = featureClient();

    assertSame(200, $client->get('/range/5')->status);
    assertSame(404, $client->get('/range/1')->status);
    assertSame(404, $client->get('/range/10')->status);
    assertSame(404, $client->get('/range/nope')->status);
});

test('backed enum query parameters are converted', function (): void {
    [$client] = featureClient();

    assertSame(['status' => 'active'], json_decode($client->get('/status?status=active')->body, true));
    assertSame(422, $client->get('/status?status=nope')->status);
    assertSame(422, $client->get('/status')->status);
});

test('backed enum DTO properties are converted by the validator', function (): void {
    [$client] = featureClient();

    $response = $client->json('POST', '/enum-body', ['status' => 'active']);
    assertSame(200, $response->status);
    assertSame(['status' => 'active', 'tag' => 'a'], json_decode($response->body, true));

    $response = $client->json('POST', '/enum-body', ['status' => 'active', 'tag' => 'b']);
    assertSame(['status' => 'active', 'tag' => 'b'], json_decode($response->body, true));

    assertSame(422, $client->json('POST', '/enum-body', ['status' => 'nope'])->status);
    assertSame(422, $client->json('POST', '/enum-body', [])->status);
});

test('a route sharing a param prefix does not shadow its shorter sibling', function (): void {
    [$client] = featureClient();

    assertSame(['route' => 'show', 'id' => 7], json_decode($client->get('/tree/7')->body, true));
    assertSame(['route' => 'link', 'id' => 7], json_decode($client->get('/tree/7/link')->body, true));
});

test('#[Cache] emits cache-control headers', function (): void {
    $response = featureClient()[0]->get('/cached');

    assertSame(200, $response->status);
    assertSame('public, max-age=60', $response->headers['cache-control']);
    assertFalse(isset($response->headers['etag']), 'etag hashing must stay opt-in');
});

test('streamed responses are materialized by the test client', function (): void {
    $response = featureClient()[0]->get('/stream');

    assertSame(200, $response->status);
    assertSame('chunk1-chunk2-chunk3', $response->body);
    assertSame(null, $response->stream);
});

test('sse responses frame data, event, id and retry lines', function (): void {
    $response = featureClient()[0]->get('/events');

    assertSame(200, $response->status);
    assertSame('text/event-stream; charset=utf-8', $response->headers['content-type']);
    assertSame("data: hello\n\nevent: tick\nid: 7\nretry: 250\ndata: one\ndata: two\n\n", $response->body);
});

test('streamed files arrive whole with a content length', function (): void {
    $response = featureClient()[0]->get('/download');

    assertSame(200, $response->status);
    assertSame("file-body\nline2\n", $response->body);
    assertSame((string) strlen("file-body\nline2\n"), $response->headers['content-length']);
});

test('#[Cache(etag: true)] answers matching conditional requests with 304', function (): void {
    [$client] = featureClient();

    $first = $client->get('/tagged');
    assertSame(200, $first->status);
    assertSame('public, max-age=60', $first->headers['cache-control']);
    $etag = $first->headers['etag'] ?? '';
    assertTrue(preg_match('/^"[0-9a-f]{64}"$/', $etag) === 1, 'etag must be a quoted sha256');

    foreach ([$etag, 'W/' . $etag, '"nope", ' . $etag, '*'] as $candidate) {
        $conditional = $client->get('/tagged', ['if-none-match' => $candidate]);
        assertSame(304, $conditional->status, 'If-None-Match: ' . $candidate);
        assertSame('', $conditional->body);
        assertSame($etag, $conditional->headers['etag']);
    }

    $miss = $client->get('/tagged', ['if-none-match' => '"bogus"']);
    assertSame(200, $miss->status);
    assertSame('{"v":1}', $miss->body);

    $head = $client->head('/tagged', ['if-none-match' => $etag]);
    assertSame(304, $head->status);
    assertFalse(isset($head->headers['content-length']), 'a 304 has no representation length');

    $post = $client->post('/tagged', '', ['if-none-match' => '*']);
    assertSame(200, $post->status, 'conditional GET must not turn a POST into a 304');
    assertFalse(isset($post->headers['etag']));
});

test('#[Deprecated] emits the deprecation and link headers', function (): void {
    $response = featureClient()[0]->get('/deprecated');

    assertSame('true', $response->headers['deprecation']);
    assertSame('</v2/deprecated>; rel="deprecation"', $response->headers['link']);
});

test('#[Version] prefixes the route path', function (): void {
    [$client] = featureClient();

    assertSame(404, $client->get('/version')->status);
    assertSame(['version' => 'v1'], json_decode($client->get('/v1/version')->body, true));
});

test('the generated Urls provider builds named routes', function (): void {
    $response = featureClient()[0]->get('/url');

    assertSame(['url' => '/v1/version'], json_decode($response->body, true));
});

test('#[Response] serializes only declared dto fields', function (): void {
    $response = featureClient()[0]->get('/serialize');

    assertSame(200, $response->status);
    assertSame(['id' => 1, 'name' => 'Ada'], json_decode($response->body, true));
    assertNotContains('secret', $response->body);
});

test('an unmapped exception becomes a generic 500 in production', function (): void {
    $response = featureClient(false)[0]->get('/boom');

    assertSame(500, $response->status);
    assertNotContains('do not leak this', $response->body);
    assertFalse(str_contains($response->body, 'RuntimeException'));
});

test('debug mode adds the exception class and location to a 500', function (): void {
    [$client, $root] = featureClient(true);
    $response = $client->get('/boom');

    assertSame(500, $response->status);
    assertContains('RuntimeException', $response->body);
    assertContains($root, $response->body);
});

test('query dto binding reuses the compiled validator in coercion mode', function (): void {
    [$client] = featureClient();

    assertSame(['q' => 'all', 'page' => 2, 'limit' => 5], json_decode($client->get('/search?page=2&limit=5')->body, true));
    $bad = $client->get('/search?page=nope&limit=99');
    assertSame(422, $bad->status);
    $details = json_decode($bad->body, true)['error']['details'];
    assertSame(['int'], $details['page']);
    assertSame(['max:50'], $details['limit']);
});

test('a lazy provider is constructed once per worker and shared by request scopes', function (): void {
    [$client] = featureClient();

    $first = json_decode($client->get('/lazy')->body, true);
    $second = json_decode($client->get('/lazy')->body, true);

    assertSame('heavy', $first['seen']);
    assertSame($first['builds'], $second['builds']);
    assertTrue($first['builds'] >= 1);
});

test('review regressions: bindings, named body, array query and response contracts', function (): void {
    [$root, $result] = buildProject('review-bindings', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(controllers: [C::class])]
final class AppModule
{
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Body;
use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Post;
use Stride\Attributes\Response;

#[Controller('')]
final class C
{
    #[Get('/maybe')]
    public function maybe(?string $q): array
    {
        return ['q' => $q];
    }

    #[Get('/enum-opt/{s?}')]
    public function enumOpt(?Word $s = null): array
    {
        return ['s' => $s?->value];
    }

    #[Get('/collide/{params}/{other}')]
    public function collide(string $params, string $other): array
    {
        return ['params' => $params, 'other' => $other];
    }

    #[Get('/array-query')]
    public function arrayQuery(TagsDto $query): array
    {
        return ['tags' => $query->tags];
    }

    #[Post('/named-body')]
    public function namedBody(#[Body(name: 'payload')] ThingDto $dto): array
    {
        return ['x' => $dto->x];
    }

    #[Get('/typed-response')]
    #[Response(200, contentType: 'application/vnd.x+json')]
    public function typedResponse(): array
    {
        return ['x' => 1];
    }

    #[Get('/response-instance')]
    #[Response(200, ThingDto::class)]
    public function responseInstance()
    {
        return \Stride\Http\Response::json(['x' => 9]);
    }
}
PHP,
        'app/Word.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nenum Word: string\n{\n    case Alpha = 'alpha';\n}\n",
        'app/ThingDto.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal readonly class ThingDto\n{\n    public function __construct(public int \$x) {}\n}\n",
        'app/TagsDto.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal readonly class TagsDto\n{\n    public function __construct(public array \$tags = []) {}\n}\n",
    ]);

    $client = new TestClient(Application::create($result->graph->appModule, root: $root));

    assertSame(['q' => null], json_decode($client->get('/maybe')->body, true));
    assertSame(['s' => null], json_decode($client->get('/enum-opt')->body, true));
    assertSame(['s' => 'alpha'], json_decode($client->get('/enum-opt/alpha')->body, true));
    assertSame(404, $client->get('/enum-opt/other')->status);
    assertSame(['params' => 'hello', 'other' => 'world'], json_decode($client->get('/collide/hello/world')->body, true));
    assertSame(['tags' => ['x', 'y']], json_decode($client->get('/array-query?tags[]=x&tags[]=y')->body, true));
    assertSame(422, $client->get('/array-query?tags=x')->status);
    assertSame(['x' => 3], json_decode($client->json('POST', '/named-body', ['payload' => ['x' => 3]])->body, true));

    $typed = $client->get('/typed-response');
    assertSame('application/vnd.x+json', $typed->headers['content-type']);
    assertSame(['x' => 9], json_decode($client->get('/response-instance')->body, true));
});

test('review regressions: nullable and optional constructor dependencies bind null', function (): void {
    [$root, $result] = buildProject('review-di-nulls', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(controllers: [C::class], providers: [NullableSvc::class, OptionalSvc::class])]
final class AppModule
{
}
PHP,
        'app/NullableSvc.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class NullableSvc\n{\n    public function __construct(private readonly ?string \$token) {}\n\n    public function value(): ?string\n    {\n        return \$this->token;\n    }\n}\n",
        'app/OptionalSvc.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Optional;\n\nfinal class OptionalSvc\n{\n    public function __construct(#[Optional] private readonly string|int|null \$token = null) {}\n\n    public function value(): string|int|null\n    {\n        return \$this->token;\n    }\n}\n",
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('')]
final class C
{
    public function __construct(
        private readonly NullableSvc $nullable,
        private readonly OptionalSvc $optional,
    ) {
    }

    #[Get('/a')]
    public function a(): array
    {
        return ['nullable' => $this->nullable->value(), 'optional' => $this->optional->value()];
    }
}
PHP,
    ]);

    $client = new TestClient(Application::create($result->graph->appModule, root: $root));
    $response = $client->get('/a');

    assertSame(200, $response->status);
    assertSame(['nullable' => null, 'optional' => null], json_decode($response->body, true));
});
