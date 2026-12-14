<?php

declare(strict_types=1);

namespace Example\Streaming;

use Generator;
use Stride\Attributes\Cache;
use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Http\Response;

#[Controller('/stream')]
final class StreamController
{
    /**
     * Server-Sent Events: the framing helper turns each event into `data:`,
     * `event:`, `id:` and `retry:` lines. The generator is only consumed by
     * send(), so events are produced lazily, one at a time.
     */
    #[Get('/events')]
    public function events(): Response
    {
        return Response::sse((static function (): Generator {
            yield ['event' => 'welcome', 'id' => '1', 'data' => 'hello'];
            yield ['event' => 'tick', 'data' => "one\ntwo", 'retry' => 500];
            yield 'done';
        })());
    }

    /** A plain chunked stream: any iterable of strings, produced lazily. */
    #[Get('/numbers')]
    public function numbers(): Response
    {
        return Response::stream((static function (): Generator {
            for ($number = 1; $number <= 5; $number++) {
                yield $number . "\n";
            }
        })());
    }

    /** Bounded-memory file streaming with a Content-Length and guessed type. */
    #[Get('/report')]
    public function report(): Response
    {
        return Response::streamFile(dirname(__DIR__) . '/resources/report.csv');
    }

    /**
     * Conditional GET: the ETag is computed only for routes that opt in, and
     * a matching If-None-Match answers 304 with no body.
     */
    #[Get('/cached')]
    #[Cache(maxAge: 60, public: true, etag: true)]
    public function cached(): array
    {
        return ['items' => [1, 2, 3], 'total' => 6];
    }
}
