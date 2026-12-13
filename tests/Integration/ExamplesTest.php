<?php

declare(strict_types=1);

namespace Stride\Tests\Integration;

use Stride\Application;
use Stride\Compiler\CompilationResult;
use Stride\Testing\TestClient;

use function Stride\Tests\assertSame;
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
    writeFiles($root, [
        'var/cache/stride/app.php' => $result->appFile,
        'var/cache/stride/routes.json' => $result->routesJson,
        'var/cache/stride/manifest.php' => $result->manifestFile,
        'var/cache/stride/preload.php' => $result->preloadFile,
    ]);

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
