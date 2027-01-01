<?php

declare(strict_types=1);

namespace Example\Fiber;

use Stride\Async\Async;
use Stride\Async\Context;
use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller]
final class FiberController
{
    /** @return array{isAsync: bool, requestTag: string} */
    #[Get('/runtime')]
    public function runtime(): array
    {
        Context::set('request_tag', 'fiber-example');

        return [
            'isAsync' => Async::isAsync(),
            'requestTag' => (string) Context::get('request_tag', ''),
        ];
    }

    /** @return array{services: array<string, string>, elapsedMs: float, mapped: array<int, int>} */
    #[Get('/fanout')]
    public function fanout(): array
    {
        $started = hrtime(true);
        $services = Async::timeout(1.0, static fn (): array => Async::all([
            'catalog' => static fn (): string => self::probeService('catalog'),
            'pricing' => static fn (): string => self::probeService('pricing'),
            'inventory' => static fn (): string => self::probeService('inventory'),
        ]));
        $elapsedMs = (hrtime(true) - $started) / 1_000_000;

        $mapped = Async::map(
            [1, 2, 3, 4],
            static function (int $value): int {
                Async::sleep(0.01);

                return $value * $value;
            },
            concurrency: 2,
        );

        return [
            'services' => $services,
            'elapsedMs' => round($elapsedMs, 2),
            'mapped' => $mapped,
        ];
    }

    private static function probeService(string $name): string
    {
        Async::sleep(0.03);

        return $name . '-ready';
    }
}
