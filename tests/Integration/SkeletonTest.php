<?php

declare(strict_types=1);

namespace Stride\Tests\Integration;

use App\AppModule;
use Stride\Application;
use Stride\Testing\TestClient;

use function Stride\Tests\assertContains;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertTrue;
use function Stride\Tests\buildSkeleton;
use function Stride\Tests\test;

function client(): TestClient
{
    return new TestClient(Application::create(AppModule::class, root: buildSkeleton()));
}

function postJson(TestClient $client, string $method, string $uri, mixed $data): \Stride\Http\Response
{
    return $client->json($method, $uri, $data);
}

test('the skeleton serves health through the compiled kernel', function (): void {
    $response = client()->get('/health');

    assertSame(200, $response->status);
    assertSame('application/json; charset=utf-8', $response->headers['content-type']);
    assertSame('{"status":"ok"}', $response->body);
});

test('global middleware wraps every response', function (): void {
    $response = client()->get('/health');

    assertTrue(isset($response->headers['x-request-id']));
    assertSame(16, strlen($response->headers['x-request-id']));
});

test('query parameters are bound and coerced', function (): void {
    $response = client()->get('/users?q=ada&page=3');

    assertSame(200, $response->status);
    assertSame(['page' => 3, 'items' => []], json_decode($response->body, true));
});

test('a bad query parameter returns 422', function (): void {
    $response = client()->get('/users?page=nope');

    assertSame(422, $response->status);
    assertSame(['error' => ['code' => 'validation_failed', 'message' => 'The given data was invalid.', 'details' => ['page' => ['int']]]], json_decode($response->body, true));
});

test('creating and reading a user uses the repository and request scope', function (): void {
    $client = client();
    $created = postJson($client, 'POST', '/users', ['name' => 'Ada', 'email' => 'ada@example.com', 'age' => 30]);

    assertSame(201, $created->status);
    assertSame(['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com', 'age' => 30], json_decode($created->body, true));

    $shown = $client->get('/users/1');
    assertSame(200, $shown->status);
    assertSame(['id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com', 'age' => 30], json_decode($shown->body, true));
});

test('a mapped exception is turned into its configured status and code', function (): void {
    $client = client();
    postJson($client, 'POST', '/users', ['name' => 'Ada', 'email' => 'ada@example.com', 'age' => 30]);
    $response = postJson($client, 'POST', '/users', ['name' => 'Ada', 'email' => 'ada@example.com', 'age' => 30]);

    assertSame(409, $response->status);
    assertSame(['error' => ['code' => 'email_already_used', 'message' => 'Request failed.']], json_decode($response->body, true));
});

test('validation failures list every field error', function (): void {
    $response = postJson(client(), 'POST', '/users', ['name' => 'A', 'email' => 'bad', 'age' => 3]);

    assertSame(422, $response->status);
    $body = json_decode($response->body, true);
    assertSame('validation_failed', $body['error']['code']);
    assertSame(['minLength:2'], $body['error']['details']['name']);
    assertSame(['email'], $body['error']['details']['email']);
    assertSame(['min:18'], $body['error']['details']['age']);
});

test('a body field with a default is optional', function (): void {
    $response = postJson(client(), 'POST', '/users', ['name' => 'Ada', 'email' => 'ada@example.com']);

    assertSame(201, $response->status);
    assertSame(18, json_decode($response->body, true)['age']);
});

test('missing required body fields are reported', function (): void {
    $response = postJson(client(), 'POST', '/users', []);

    assertSame(422, $response->status);
    $details = json_decode($response->body, true)['error']['details'];
    assertSame(['required'], $details['name']);
    assertSame(['required'], $details['email']);
    assertSame(false, array_key_exists('age', $details));
});

test('invalid json is a 400 instead of a 500', function (): void {
    $response = client()->post('/users', '{oops', ['content-type' => 'application/json']);

    assertSame(400, $response->status);
    assertSame('invalid_json', json_decode($response->body, true)['error']['code']);
});

test('a request-scoped provider does not leak between requests', function (): void {
    $client = client();

    assertSame(['id' => 7], json_decode($client->get('/users/me', ['x-api-key' => 'dev-key', 'x-user-id' => '7'])->body, true));
    assertSame(['id' => 8], json_decode($client->get('/users/me', ['x-api-key' => 'dev-key', 'x-user-id' => '8'])->body, true));
});

test('route middleware short-circuits with the mapped http error', function (): void {
    $response = client()->get('/users/me');

    assertSame(401, $response->status);
    assertSame(['error' => ['code' => 'invalid_api_key', 'message' => 'Invalid API key.']], json_decode($response->body, true));
});

test('unknown paths and methods produce 404 and 405', function (): void {
    $notFound = client()->get('/missing');
    assertSame(404, $notFound->status);
    assertSame('not_found', json_decode($notFound->body, true)['error']['code']);

    $headMissing = client()->head('/missing');
    assertSame(404, $headMissing->status);
    assertSame('', $headMissing->body, 'HEAD suppresses the body of rendered errors too');
    assertSame(
        (string) strlen($notFound->body),
        $headMissing->headers['content-length'] ?? null,
    );

    $notAllowed = client()->put('/users', '');
    assertSame(405, $notAllowed->status);
    assertSame('GET, HEAD, POST', $notAllowed->headers['allow']);
});

test('a trailing slash is not silently redirected', function (): void {
    $client = client();

    assertSame(404, $client->get('/health/')->status);
    assertSame(404, $client->get('/users/')->status);
});

test('options and head follow the route table', function (): void {
    $client = client();
    $options = $client->options('/users');
    assertSame(204, $options->status);
    assertSame('GET, HEAD, POST', $options->headers['allow']);
    assertSame('', $options->body);

    $get = $client->get('/users');
    $head = $client->head('/users');
    assertSame(200, $head->status);
    assertSame('', $head->body);
    assertSame('application/json; charset=utf-8', $head->headers['content-type']);
    assertSame(
        (string) strlen($get->body),
        $head->headers['content-length'] ?? null,
        'HEAD reports the length a GET would have',
    );
});

test('payloads over the configured body limit are rejected before dispatch', function (): void {
    $response = client()->post('/users', str_repeat('x', 1_048_577), ['content-type' => 'application/json']);

    assertSame(413, $response->status);
    assertSame('payload_too_large', json_decode($response->body, true)['error']['code']);

    $head = client()->request('HEAD', '/users', str_repeat('x', 1_048_577));
    assertSame(413, $head->status);
    assertSame('', $head->body, 'HEAD suppresses the body of a 413 too');
    assertSame((string) strlen($response->body), $head->headers['content-length'] ?? null);
});

test('an exception with a public message is rendered by the handler', function (): void {
    $response = client()->get('/users/42');

    assertSame(404, $response->status);
    assertContains('User not found.', $response->body);
});
