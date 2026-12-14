<?php

declare(strict_types=1);

namespace Stride\Packages\Psr7;

use GuzzleHttp\Psr7\Response as GuzzleResponse;
use GuzzleHttp\Psr7\ServerRequest as GuzzleServerRequest;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Stride\Http\Request;
use Stride\Http\Response;

/**
 * Loss-aware conversion between Stride's lean HTTP types and PSR-7.
 *
 * Header multi-values are joined with `, ` (Stride headers are a flat
 * lower-case map), the PSR parsed body is ignored in favour of the raw
 * stream (Stride handlers read `$request->body`/`json()`), and route
 * parameters travel as the `params` request attribute. Streaming Stride
 * responses are materialized; PSR streams are read fully and rewound when
 * seekable so the source message stays readable afterwards.
 */
final class Psr7Converter
{
    public static function toServerRequest(Request $request): ServerRequestInterface
    {
        $query = http_build_query($request->query, '', '&', PHP_QUERY_RFC3986);
        $uri = new Uri($request->path . ($query !== '' ? '?' . $query : ''));

        $serverParams = $request->remoteIp !== '' ? ['REMOTE_ADDR' => $request->remoteIp] : [];
        $psr = new GuzzleServerRequest($request->method, $uri, $request->headers, Utils::streamFor($request->body), '1.1', $serverParams);
        $psr = $psr->withQueryParams($request->query);
        if ($request->params !== []) {
            $psr = $psr->withAttribute('params', $request->params);
        }

        return $psr;
    }

    public static function fromServerRequest(ServerRequestInterface $request): Request
    {
        $query = [];
        parse_str($request->getUri()->getQuery(), $query);

        $params = [];
        $attribute = $request->getAttribute('params');
        if (is_array($attribute)) {
            foreach ($attribute as $name => $value) {
                if (is_string($name) && ($value === null || is_scalar($value))) {
                    $params[$name] = $value === null ? null : (string) $value;
                }
            }
        }

        $server = $request->getServerParams();
        $remoteIp = isset($server['REMOTE_ADDR']) && is_scalar($server['REMOTE_ADDR'])
            ? (string) $server['REMOTE_ADDR']
            : '';

        return new Request(
            method: $request->getMethod(),
            path: $request->getUri()->getPath() !== '' ? $request->getUri()->getPath() : '/',
            query: $query,
            headers: self::flattenHeaders($request->getHeaders()),
            body: self::readStream($request->getBody()),
            params: $params,
            remoteIp: $remoteIp,
        );
    }

    public static function toResponse(Response $response): ResponseInterface
    {
        $body = $response->stream !== null ? $response->bufferedBody() : $response->body;

        return new GuzzleResponse($response->status, $response->headers, Utils::streamFor($body));
    }

    public static function fromResponse(ResponseInterface $response): Response
    {
        return new Response(
            $response->getStatusCode(),
            self::flattenHeaders($response->getHeaders()),
            self::readStream($response->getBody()),
        );
    }

    /**
     * @param array<string, array<string>> $headers
     * @return array<string, string>
     */
    private static function flattenHeaders(array $headers): array
    {
        $flat = [];
        foreach ($headers as $name => $values) {
            $flat[strtolower($name)] = implode(', ', $values);
        }

        return $flat;
    }

    private static function readStream(StreamInterface $stream): string
    {
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $body = $stream->getContents();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        return $body;
    }
}
