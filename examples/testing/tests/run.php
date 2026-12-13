<?php

declare(strict_types=1);

use Example\Testing\AppModule;
use Stride\Application;
use Stride\Http\Response;
use Stride\Testing\TestClient;

$root = dirname(__DIR__);
$repo = dirname($root, 2);

require $repo . '/src/autoload.php';

$build = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($repo . '/bin/stride') . ' build --root ' . escapeshellarg($root);
exec($build, $output, $code);
if ($code !== 0) {
    fwrite(STDERR, "build failed:\n" . implode("\n", $output) . "\n");
    exit(1);
}

$client = new TestClient(Application::create(AppModule::class, root: $root));

$checks = 0;
$failures = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $checks, $failures;
    $checks++;
    if ($ok) {
        echo "ok   {$label}\n";

        return;
    }
    $failures++;
    echo "FAIL {$label}" . ($detail === '' ? '' : " ({$detail})") . "\n";
}

function same(string $label, mixed $expected, mixed $actual): void
{
    check($label, $expected === $actual, 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
}

function decoded(Response $response): mixed
{
    return json_decode($response->body, true);
}

$response = $client->get('/quotes');
same('GET /quotes is 200', 200, $response->status);
same('GET /quotes lists the seed data', 3, count(decoded($response)['data']));

$response = $client->get('/quotes/1');
same('GET /quotes/1 is 200', 200, $response->status);
same('GET /quotes/1 returns the quote', 'Edsger Dijkstra', decoded($response)['author']);

$response = $client->get('/quotes/999');
same('GET /quotes/999 is 404', 404, $response->status);
same('a missing quote has an error code', 'quote_not_found', decoded($response)['error']['code']);

$response = $client->json('POST', '/quotes', [
    'author' => 'Grace Hopper',
    'text' => 'The most dangerous phrase is we have always done it this way.',
]);
same('POST /quotes is 201', 201, $response->status);
same('POST /quotes returns the new id', 4, decoded($response)['id']);
same('POST /quotes filters to the response shape', ['id', 'author', 'text'], array_keys(decoded($response)));

$response = $client->json('POST', '/quotes', ['author' => '', 'text' => 'no']);
same('POST /quotes with invalid data is 422', 422, $response->status);
same('validation errors name the fields', ['author', 'text'], array_keys(decoded($response)['error']['details']));

$response = $client->delete('/quotes/2');
same('DELETE /quotes/2 is 204', 204, $response->status);
same('DELETE /quotes/2 has an empty body', '', $response->body);
same('DELETE /quotes/2 removed the quote', 404, $client->get('/quotes/2')->status);

$response = $client->head('/quotes');
same('HEAD /quotes keeps the status', 200, $response->status);
same('HEAD /quotes has no body', '', $response->body);

$response = $client->options('/quotes');
same('OPTIONS /quotes is 204', 204, $response->status);
same('OPTIONS /quotes lists the methods', 'GET, HEAD, POST', $response->headers['allow'] ?? '');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
