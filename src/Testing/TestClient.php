<?php

declare(strict_types=1);

namespace Stride\Testing;

use Stride\Application;
use Stride\Http\Request;
use Stride\Http\Response;

final class TestClient
{
    /** @var array<string, string> */
    private array $headers = [];

    public function __construct(private readonly Application $app) {}

    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->headers[strtolower($name)] = $value;

        return $clone;
    }

    /** @param array<string, string> $headers */
    public function get(string $uri, array $headers = []): Response
    {
        return $this->request('GET', $uri, '', $headers);
    }

    /** @param array<string, string> $headers */
    public function head(string $uri, array $headers = []): Response
    {
        return $this->request('HEAD', $uri, '', $headers);
    }

    /** @param array<string, string> $headers */
    public function options(string $uri, array $headers = []): Response
    {
        return $this->request('OPTIONS', $uri, '', $headers);
    }

    /** @param array<string, string> $headers */
    public function delete(string $uri, array $headers = []): Response
    {
        return $this->request('DELETE', $uri, '', $headers);
    }

    /** @param array<string, string> $headers */
    public function post(string $uri, string $body = '', array $headers = []): Response
    {
        return $this->request('POST', $uri, $body, $headers);
    }

    /** @param array<string, string> $headers */
    public function put(string $uri, string $body = '', array $headers = []): Response
    {
        return $this->request('PUT', $uri, $body, $headers);
    }

    /** @param array<string, string> $headers */
    public function patch(string $uri, string $body = '', array $headers = []): Response
    {
        return $this->request('PATCH', $uri, $body, $headers);
    }

    /** @param array<string, string> $headers */
    public function json(string $method, string $uri, mixed $data, array $headers = []): Response
    {
        $body = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $this->request($method, $uri, $body, array_merge(['content-type' => 'application/json'], $headers));
    }

    /** @param array<string, string> $headers */
    public function request(string $method, string $uri, string $body = '', array $headers = []): Response
    {
        $path = parse_url($uri, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';

        $query = [];
        $queryString = parse_url($uri, PHP_URL_QUERY);
        if (is_string($queryString) && $queryString !== '') {
            parse_str($queryString, $query);
        }

        $normalized = $this->headers;
        foreach ($headers as $name => $value) {
            $normalized[strtolower($name)] = $value;
        }

        $response = $this->app->handle(new Request(
            method: $method,
            path: $path,
            query: $query,
            headers: $normalized,
            body: $body,
            remoteIp: '127.0.0.1',
        ));

        // a test client reads the whole response, like a real client would:
        // stream bodies are materialized so assertions see the full payload
        if ($response->stream !== null) {
            $response->bufferedBody();
        }

        return $response;
    }
}
