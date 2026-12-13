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

/** @return array{string, CompilationResult} */
function buildNativeFixture(): array
{
    static $built = null;
    if ($built !== null) {
        return $built;
    }

    $root = tempDirectory('native-parity');
    copyTree(repositoryRoot() . '/tests/Fixtures/native', $root);
    $result = compileProject($root);
    if (!$result->ok()) {
        fail('native fixture failed to compile: ' . diagnosticText($result));
    }
    writeFiles($root, [
        'var/cache/stride/app.php' => $result->appFile,
        'var/cache/stride/routes.json' => $result->routesJson,
        'var/cache/stride/manifest.php' => $result->manifestFile,
        'var/cache/stride/preload.php' => $result->preloadFile,
    ]);

    return $built = [$root, $result];
}

/** @return array<string, mixed> */
function fixtureJson(string $name): array
{
    $file = repositoryRoot() . '/tests/Fixtures/native/' . $name;
    $decoded = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        fail($file . ' is not a JSON object');
    }

    return $decoded;
}

test('the shared native fixture matches the compiled route table', function (): void {
    [, $result] = buildNativeFixture();
    $generated = json_decode($result->routesJson, true, 512, JSON_THROW_ON_ERROR);
    $shared = fixtureJson('routes.json');

    assertSame(2, $shared['schema']);
    $project = static fn (array $routes): array => array_map(static fn (array $route): array => [
        'id' => $route['id'],
        'method' => $route['method'],
        'path' => $route['path'],
        'params' => $route['params'],
        'name' => $route['name'],
    ], $routes);

    assertSame($project($shared['routes']), $project($generated['routes']));
});

test('the php router answers every shared native case', function (): void {
    [$root] = buildNativeFixture();
    $client = new TestClient(Application::create(\Parity\AppModule::class, root: $root));
    $cases = fixtureJson('cases.json')['cases'];

    foreach ($cases as $case) {
        $label = $case['method'] . ' ' . $case['path'];
        $response = $client->request($case['method'], $case['path']);
        assertSame($case['status'], $response->status, $label);

        if ($case['status'] !== 200) {
            continue;
        }
        $body = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        assertSame($case['handler'], $body['handler'], $label);
        $params = [];
        foreach ($body['params'] as $name => $value) {
            $params[$name] = $value === null ? null : (string) $value;
        }
        assertSame($case['params'], $params, $label);
    }
});
