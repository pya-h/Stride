<?php

declare(strict_types=1);

namespace Stride\Tests\Integration;

use Stride\Application;
use Stride\Compiler\CompilationResult;
use Stride\Testing\TestClient;

use function Stride\Tests\assertFalse;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertTrue;
use function Stride\Tests\compileProject;
use function Stride\Tests\copyTree;
use function Stride\Tests\diagnosticText;
use function Stride\Tests\fail;
use function Stride\Tests\repositoryRoot;
use function Stride\Tests\tempDirectory;
use function Stride\Tests\test;
use function Stride\Tests\writeFiles;

/**
 * Examples are real projects, built once per process: loading the same class
 * twice from two temp copies would redeclare it.
 *
 * @return array{string, CompilationResult}
 */
function buildExample(string $name): array
{
    static $built = [];
    if (isset($built[$name])) {
        return $built[$name];
    }

    $root = tempDirectory('example-' . $name);
    copyTree(repositoryRoot() . '/examples/' . $name, $root);
    $result = compileProject($root);
    if (!$result->ok()) {
        fail($name . ' example failed to compile: ' . diagnosticText($result));
    }
    $artifacts = [
        'var/cache/stride/app.php' => $result->appFile,
        'var/cache/stride/routes.json' => $result->routesJson,
        'var/cache/stride/manifest.php' => $result->manifestFile,
        'var/cache/stride/preload.php' => $result->preloadFile,
    ];
    foreach ($result->extraArtifacts as $path => $contents) {
        $artifacts[$path] = $contents;
    }
    writeFiles($root, $artifacts);

    return $built[$name] = [$root, $result];
}

test('the hello example compiles and serves its routes', function (): void {
    [$root, $result] = buildExample('hello');
    assertSame(4, count($result->graph->routes));

    $client = new TestClient(Application::create(\Example\Hello\AppModule::class, root: $root));

    assertSame(['message' => 'Hello, Stride!'], json_decode($client->get('/')->body, true));
    assertSame(['message' => 'Hello, Ada!'], json_decode($client->get('/hello/Ada')->body, true));
    assertSame(['n' => 7, 'square' => 49], json_decode($client->get('/square/7')->body, true));
    assertSame(404, $client->get('/square/nope')->status);
    assertSame(422, $client->get('/greet?times=nope')->status);
    assertSame(['message' => 'Hello, PHP! Hello, PHP! '], json_decode($client->get('/greet?name=PHP&times=2')->body, true));
});

test('the env example compiles and serves generated typed env accessors', function (): void {
    [$root, $result] = buildExample('env');
    assertSame(2, count($result->graph->routes));
    assertTrue(is_file($root . '/config/env.php'), 'the generated env accessors are part of the example');

    $client = new TestClient(Application::create(\Example\Env\AppModule::class, root: $root));

    assertSame([
        'app' => ['name' => 'Stride Env Example', 'debug' => true],
        'http' => ['port' => 8080, 'maxBodyBytes' => 65536],
        'rate' => 0.15,
        'launched' => '2026-01-02',
        'featurePreview' => true,
        'database' => ['host' => 'localhost', 'port' => 5432, 'name' => 'stride'],
        'config' => ['name' => 'Stride Env Example', 'debug' => true, 'maxBodyBytes' => 65536],
    ], json_decode($client->get('/env')->body, true));

    assertSame([
        'name' => 'string',
        'debug' => 'bool',
        'httpPort' => 'int',
        'maxBodyBytes' => 'int',
        'rate' => 'float',
        'launched' => 'DateTimeImmutable',
        'featurePreview' => 'bool',
        'port' => 'int',
    ], json_decode($client->get('/env/types')->body, true));
});

test('the tasks example compiles and exercises DI, shapes, enums and errors', function (): void {
    [$root, $result] = buildExample('tasks');
    assertSame(6, count($result->graph->routes));

    $client = new TestClient(Application::create(\Example\Tasks\AppModule::class, root: $root));
    $auth = ['authorization' => 'Bearer dev-token'];

    assertSame(401, $client->get('/tasks')->status);

    $list = $client->get('/tasks', $auth);
    assertSame(200, $list->status);
    assertSame('private, max-age=30', $list->headers['cache-control']);
    assertSame(3, count(json_decode($list->body, true)['data']));

    $show = $client->get('/tasks/1', $auth);
    assertSame(['id' => 1, 'title' => 'Write the Stride examples', 'done' => false, 'priority' => 'high'], json_decode($show->body, true));

    assertSame(404, $client->get('/tasks/999', $auth)->status);

    $link = json_decode($client->get('/tasks/1/link', $auth + ['x-request-id' => 'req-42'])->body, true);
    assertSame('/tasks/1', $link['url']);
    assertSame('req-42', $link['requestId']);

    $created = $client->json('POST', '/tasks', ['title' => 'Ship it', 'priority' => 'low'], $auth);
    assertSame(201, $created->status);
    assertSame('low', json_decode($created->body, true)['priority']);

    $defaulted = $client->json('POST', '/tasks', ['title' => 'Default priority'], $auth);
    assertSame('medium', json_decode($defaulted->body, true)['priority']);

    assertSame(422, $client->json('POST', '/tasks', ['title' => 'x'], $auth)->status);
    assertSame(422, $client->json('POST', '/tasks', ['title' => 'Bad priority', 'priority' => 'urgent'], $auth)->status);

    $patched = $client->json('PATCH', '/tasks/2', ['done' => true], $auth);
    assertSame(true, json_decode($patched->body, true)['done']);

    assertSame(204, $client->delete('/tasks/3', $auth)->status);
    assertSame(404, $client->delete('/tasks/3', $auth)->status);
});

test('the testing example compiles and answers through TestClient', function (): void {
    [$root, $result] = buildExample('testing');
    assertSame(4, count($result->graph->routes));

    $client = new TestClient(Application::create(\Example\Testing\AppModule::class, root: $root));

    assertSame(200, $client->get('/quotes')->status);
    assertSame(404, $client->get('/quotes/999')->status);
    assertSame(201, $client->json('POST', '/quotes', ['author' => 'Grace Hopper', 'text' => 'A ship in port is safe, but that is not what ships are for.'])->status);
    assertSame(422, $client->json('POST', '/quotes', ['author' => '', 'text' => 'no'])->status);
    assertSame(204, $client->delete('/quotes/1')->status);
});

test('the streaming example serves streams, SSE, files and conditional GET', function (): void {
    [$root, $result] = buildExample('streaming');
    assertSame(4, count($result->graph->routes));

    $client = new TestClient(Application::create(\Example\Streaming\AppModule::class, root: $root));

    $events = $client->get('/stream/events');
    assertSame(200, $events->status);
    assertSame('text/event-stream; charset=utf-8', $events->headers['content-type']);
    assertSame(
        "event: welcome\nid: 1\ndata: hello\n\nevent: tick\nretry: 500\ndata: one\ndata: two\n\ndata: done\n\n",
        $events->body,
    );

    assertSame("1\n2\n3\n4\n5\n", $client->get('/stream/numbers')->body);

    $contents = (string) file_get_contents($root . '/resources/report.csv');
    $report = $client->get('/stream/report');
    assertSame($contents, $report->body);
    assertSame((string) strlen($contents), $report->headers['content-length'] ?? null);

    $cached = $client->get('/stream/cached');
    assertSame('public, max-age=60', $cached->headers['cache-control']);
    $etag = $cached->headers['etag'] ?? '';
    assertSame(304, $client->get('/stream/cached', ['if-none-match' => $etag])->status);

    $head = $client->head('/stream/cached');
    assertSame('', $head->body);
    assertSame((string) strlen($cached->body), $head->headers['content-length'] ?? null);
});

test('the lifecycle example scopes providers, middleware, CORS and route metadata', function (): void {
    [$root, $result] = buildExample('lifecycle');
    assertSame(4, count($result->graph->routes));

    $client = new TestClient(Application::create(\Example\Lifecycle\AppModule::class, root: $root));

    $first = $client->get('/api/context', ['origin' => 'https://a.test', 'x-request-id' => 'r1']);
    assertSame(['requestId' => 'r1', 'serial' => 1], json_decode($first->body, true));
    assertSame('1', $first->headers['x-audit-serial'] ?? null, 'middleware and handler share one scoped instance');
    assertSame('r1', $first->headers['x-audit-request'] ?? null);
    assertSame('*', $first->headers['access-control-allow-origin'] ?? null);

    $second = $client->get('/api/context', ['origin' => 'https://a.test', 'x-request-id' => 'r2']);
    assertSame(['requestId' => 'r2', 'serial' => 2], json_decode($second->body, true));

    $plain = $client->get('/api/plain', ['x-request-id' => 'r3']);
    assertSame(['requestId' => 'r3', 'serial' => 3], json_decode($plain->body, true));
    assertFalse(isset($plain->headers['x-audit-serial']), 'route middleware only decorates its own routes');

    $missing = $client->get('/missing', ['origin' => 'https://a.test']);
    assertSame(404, $missing->status);
    assertSame('*', $missing->headers['access-control-allow-origin'] ?? null, 'global middleware wraps 404s');

    $preflight = $client->options('/api/context', ['origin' => 'https://a.test', 'access-control-request-method' => 'GET']);
    assertSame(204, $preflight->status);
    assertSame('*', $preflight->headers['access-control-allow-origin'] ?? null);

    assertSame(200, $client->get('/v1/api/info')->status);
    assertSame(404, $client->get('/api/info')->status);

    $legacy = $client->get('/api/legacy');
    assertSame('true', $legacy->headers['deprecation'] ?? null);
    assertSame('</api/context>; rel="deprecation"', $legacy->headers['link'] ?? null);
});

test('the lazy example defers a provider until first use', function (): void {
    [$root, $result] = buildExample('lazy');
    assertSame(3, count($result->graph->routes));

    $client = new TestClient(Application::create(\Example\Lazy\AppModule::class, root: $root));

    $boot = static fn (): mixed => json_decode($client->get('/reports/boot')->body, true);
    assertSame(['builds' => 0], $boot(), 'auto-lazy providers are not constructed at boot');
    assertSame(['builds' => 0], $boot());
    assertSame(['report' => 'report:ada', 'builds' => 1], json_decode($client->get('/reports/ada')->body, true));
    assertSame(['builds' => 1], $boot(), 'constructed once per worker');
    assertSame(['formatted' => 'ADA!', 'builds' => 1], json_decode($client->get('/reports/format/ada')->body, true));
});

test('the database example wires the optional stride/db package through DI', function (): void {
    if (!extension_loaded('pdo_sqlite')) {
        return;
    }

    [$root, $result] = buildExample('database');
    assertSame(2, count($result->graph->routes));
    assertTrue(str_contains($result->appFile, 'Stride\\Db\\PdoDatabase'), 'compiled app should reference the bound DB implementation');

    // "unused means unused" in practice: an app that never binds DB compiles to an artifact with no DB references.
    [, $hello] = buildExample('hello');
    assertFalse(str_contains($hello->appFile, 'Stride\\Db\\'));
    assertFalse(str_contains($hello->routesJson, 'Stride\\Db\\'));

    $client = new TestClient(Application::create($result->graph->appModule, root: $root));

    assertSame([], json_decode($client->get('/notes')->body, true));

    $created = $client->json('POST', '/notes', ['body' => 'first']);
    assertSame(201, $created->status);
    assertSame(['id' => 1, 'body' => 'first'], json_decode($created->body, true));

    $created2 = $client->json('POST', '/notes', ['body' => 'second']);
    assertSame(['id' => 2, 'body' => 'second'], json_decode($created2->body, true));

    assertSame([
        ['id' => 1, 'body' => 'first'],
        ['id' => 2, 'body' => 'second'],
    ], json_decode($client->get('/notes')->body, true));

    assertSame(422, $client->json('POST', '/notes', ['body' => ''])->status);
});

test('the cache example wires the optional stride/cache package through DI', function (): void {
    [$root, $result] = buildExample('cache');
    assertSame(1, count($result->graph->routes));

    [, $hello] = buildExample('hello');
    assertFalse(str_contains($hello->appFile, 'Stride\\Cache\\'));
    assertFalse(str_contains($hello->routesJson, 'Stride\\Cache\\'));

    $client = new TestClient(Application::create($result->graph->appModule, root: $root));
    $response = $client->get('/counter/foo');
    assertSame(200, $response->status);
    assertSame(['count' => 1], json_decode($response->body, true));
});

test('the log example wires the optional stride/log package through DI', function (): void {
    if (!interface_exists('Psr\Log\LoggerInterface')) {
        return; // psr/log is a monorepo dev dependency; the native CI job runs without vendor/
    }

    [$root, $result] = buildExample('log');
    assertSame(1, count($result->graph->routes));

    [, $hello] = buildExample('hello');
    assertFalse(str_contains($hello->appFile, 'Stride\\Log\\'));
    assertFalse(str_contains($hello->routesJson, 'Stride\\Log\\'));

    $client = new TestClient(Application::create($result->graph->appModule, root: $root));
    $response = $client->get('/log/hello');
    assertSame(200, $response->status);
    assertSame(['ok' => true], json_decode($response->body, true));
});

test('the orm example wires entities, generated client and relations through DI', function (): void {
    if (!extension_loaded('pdo_sqlite')) {
        return;
    }

    [$root, $result] = buildExample('orm');
    assertSame(5, count($result->graph->routes));
    assertTrue(is_file($root . '/app/Orm/Client.php'), 'build must emit the generated ORM client');

    [, $hello] = buildExample('hello');
    assertFalse(str_contains($hello->appFile, 'Stride\\Orm\\'));

    $db = \Stride\Db\PdoDatabase::fromDsn('sqlite:' . $root . '/var/app.sqlite');
    $ran = (new \Stride\Db\Migration\Migrator($db, $root . '/database/migrations'))->migrate();
    assertSame(['20261215_000001_create_users_and_posts.php'], $ran);

    $client = new TestClient(Application::create($result->graph->appModule, root: $root));
    assertSame([], json_decode($client->get('/users')->body, true));

    $created = $client->json('POST', '/users', ['name' => 'Ada', 'email' => 'ada@example.com', 'age' => 30]);
    assertSame(201, $created->status);
    assertSame(
        ['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com', 'age' => 30, 'posts' => []],
        json_decode($created->body, true),
    );

    $post = $client->json('POST', '/users/1/posts', ['title' => 'Hello ORM']);
    assertSame(201, $post->status);
    assertSame(['id' => 1, 'title' => 'Hello ORM', 'author_id' => 1], json_decode($post->body, true));

    $user = json_decode($client->get('/users/1')->body, true);
    assertSame([['id' => 1, 'title' => 'Hello ORM']], $user['posts'] ?? null);
    assertSame(404, $client->get('/users/99')->status);
    assertSame(422, $client->json('POST', '/users', ['name' => 'A', 'email' => 'bad', 'age' => 17])->status);
});

test('the async example compiles and exercises Option B DB, fanout and workflow routes', function (): void {
    if (!extension_loaded('pdo_sqlite')) {
        return;
    }

    [$root, $result] = buildExample('async');
    assertSame(5, count($result->graph->routes));

    $client = new TestClient(Application::create($result->graph->appModule, root: $root));

    $runtime = json_decode($client->get('/runtime')->body, true);
    assertFalse($runtime['isAsync']);
    assertSame(0, $runtime['currentId']);
    assertSame('sqlite', $runtime['driverName']);
    assertSame(\Stride\Db\PdoDatabase::class, $runtime['dbClass']);
    assertSame('async-demo', $runtime['requestTag']);

    $fanout = json_decode($client->get('/fanout')->body, true);
    assertSame(['serviceA' => 'ok-a', 'serviceB' => 'ok-b'], $fanout['all']);
    assertSame([1, 4, 9, 16, 25], $fanout['mapped']);

    $workflow = json_decode($client->get('/workflow')->body, true);
    assertSame(['first' => 'done-1', 'second' => 'done-2'], $workflow['results']);
    assertSame(['step-1', 'step-2'], $workflow['channel']);
    assertFalse($workflow['cancelled']);

    $created = $client->json('POST', '/notes', ['body' => 'hello async']);
    assertSame(201, $created->status);
    assertSame(['id' => 1, 'body' => 'hello async'], json_decode($created->body, true));
    assertSame([['id' => 1, 'body' => 'hello async']], json_decode($client->get('/notes')->body, true));
});

test('the fiber example compiles and demonstrates cooperative fanout without optional I/O clients', function (): void {
    [$root, $result] = buildExample('fiber');
    assertSame(2, count($result->graph->routes));

    $client = new TestClient(Application::create($result->graph->appModule, root: $root));

    assertSame(
        ['isAsync' => false, 'requestTag' => 'fiber-example'],
        json_decode($client->get('/runtime')->body, true),
    );

    $fanout = json_decode($client->get('/fanout')->body, true);
    assertSame([
        'catalog' => 'catalog-ready',
        'pricing' => 'pricing-ready',
        'inventory' => 'inventory-ready',
    ], $fanout['services']);
    assertSame([1, 4, 9, 16], $fanout['mapped']);
    assertTrue(is_numeric($fanout['elapsedMs']));
});

test('the threads example compiles #[ParallelTask] and runs hash batches on ProcessThreadPool', function (): void {
    if (!function_exists('pcntl_fork') || !function_exists('stream_socket_pair')) {
        return;
    }

    [$root, $result] = buildExample('threads');
    assertSame(2, count($result->graph->routes));

    $client = new TestClient(Application::create($result->graph->appModule, root: $root));

    $caps = json_decode($client->get('/capabilities')->body, true);
    assertSame('process', $caps['activePool']['engine']);
    assertSame(2, $caps['activePool']['max_workers']);

    $batch = $client->json('POST', '/hash-batch', ['labels' => ['alpha', 'beta'], 'rounds' => 10]);
    assertSame(200, $batch->status);
    $payload = json_decode($batch->body, true);
    assertSame(2, count($payload['results']));

    $expectedAlpha = 'alpha';
    for ($i = 0; $i < 10; $i++) {
        $expectedAlpha = hash('sha256', $expectedAlpha);
    }
    assertSame('alpha', $payload['results'][0]['label']);
    assertSame($expectedAlpha, $payload['results'][0]['digest']);
    assertTrue($payload['results'][0]['pid'] > 0);
});
