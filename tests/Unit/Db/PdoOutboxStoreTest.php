<?php

declare(strict_types=1);

namespace Stride\Tests\Unit\Db;

use Stride\Config\Config;
use Stride\Db\PdoDatabase;
use Stride\Db\PdoOutboxStore;
use Stride\Events\Outbox\OutboxMessage;

use function Stride\Tests\assertSame;
use function Stride\Tests\test;

if (!extension_loaded('pdo_sqlite')) {
    return;
}

final readonly class PdoOutboxTestEvent
{
    public function __construct(public int $id) {}
}

function outboxDatabase(): PdoDatabase
{
    return new PdoDatabase(new Config([
        'database' => [
            'default' => 'app',
            'connections' => [
                'app' => ['dsn' => 'sqlite::memory:'],
            ],
        ],
    ]));
}

test('pdo outbox store persists, claims, acknowledges and retries messages', function (): void {
    $store = new PdoOutboxStore(outboxDatabase());
    $id = $store->add(new OutboxMessage(
        eventClass: PdoOutboxTestEvent::class,
        payload: '{"id":7}',
        headers: ['trace-id' => 'trace'],
        createdAt: 100,
        availableAt: 100,
    ));

    $claimed = $store->claim('worker-a', 10, 60);
    assertSame(1, count($claimed));
    assertSame($id, $claimed[0]->id);
    assertSame(PdoOutboxTestEvent::class, $claimed[0]->eventClass);
    assertSame(['trace-id' => 'trace'], $claimed[0]->headers);

    $store->retry($id, 1, time() + 60, 'temporary');
    assertSame([], $store->claim('worker-b', 10, 60));

    $store->acknowledge($id);
});
