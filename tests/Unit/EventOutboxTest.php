<?php

declare(strict_types=1);

namespace Stride\Tests\Unit;

use Stride\Events\EventBus;
use Stride\Events\Outbox\ArrayOutboxStore;
use Stride\Events\Outbox\JsonEventSerializer;
use Stride\Events\Outbox\OutboxPublisher;
use Stride\Events\Outbox\OutboxWorker;
use Stride\Events\Outbox\RedisStreamsBroker;

use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\test;

final readonly class EventOutboxTestEvent
{
    public function __construct(public int $id) {}
}

test('outbox publisher serializes events and worker dispatches them', function (): void {
    $store = new ArrayOutboxStore();
    $serializer = new JsonEventSerializer();
    $publisher = new OutboxPublisher($store, $serializer);
    $calls = [];
    $events = new EventBus([
        EventOutboxTestEvent::class => [
            static function (object $event) use (&$calls): void {
                if ($event instanceof EventOutboxTestEvent) {
                    $calls[] = $event->id;
                }
            },
        ],
    ]);

    $publisher->publish(new EventOutboxTestEvent(42));
    $worker = new OutboxWorker($store, $serializer, $events);

    assertSame(1, $worker->runOnce('worker-a'));
    assertSame([42], $calls);
    assertSame(0, $worker->runOnce('worker-a'));
});

test('redis streams broker publishes outbox envelopes', function (): void {
    $client = new class () {
        /** @var array<int, mixed> */
        public array $entry = [];

        /** @param array<string, string> $fields */
        public function xAdd(string $stream, string $id, array $fields): void
        {
            $this->entry = [$stream, $id, $fields];
        }
    };
    $broker = new RedisStreamsBroker($client, 'stride-events');
    $broker->publish(new \Stride\Events\Outbox\OutboxMessage(
        eventClass: EventOutboxTestEvent::class,
        payload: '{"id":42}',
        headers: [],
        createdAt: 100,
        availableAt: 100,
    ));

    assertSame('stride-events', $client->entry[0]);
    assertSame('*', $client->entry[1]);
    assertSame(true, is_string($client->entry[2]['payload'] ?? null));
});

test('outbox stores enforce valid worker configuration', function (): void {
    assertThrows(\InvalidArgumentException::class, static fn (): \Stride\Events\Outbox\OutboxWorker => new \Stride\Events\Outbox\OutboxWorker(
        new ArrayOutboxStore(),
        new JsonEventSerializer(),
        new EventBus(),
        maxAttempts: 0,
    ));

    assertThrows(\InvalidArgumentException::class, static fn (): mixed => (new ArrayOutboxStore())->claim('worker', 0, 60));
});
