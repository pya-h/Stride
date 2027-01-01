<?php

declare(strict_types=1);

namespace Example\Async;

use Stride\Async\Async;
use Stride\Async\CancellationToken;
use Stride\Async\Concurrency\Channel;
use Stride\Async\Concurrency\Semaphore;
use Stride\Async\Concurrency\TaskGroup;
use Stride\Async\Context;
use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Post;
use Stride\Attributes\Returns;
use Stride\Db\Database;

#[Controller]
final class AsyncController
{
    private bool $schemaReady = false;

    public function __construct(
        private readonly Database $db,
        private readonly OptionBDatabase $optionB,
    ) {}

    /** @return array{isAsync: bool, currentId: int, driverName: string, dbClass: string, requestTag: string} */
    #[Get('/runtime')]
    public function runtime(): array
    {
        Context::set('request_tag', 'async-demo');
        $cleaned = false;
        Async::defer(static function () use (&$cleaned): void {
            $cleaned = true;
        });

        return [
            'isAsync' => Async::isAsync(),
            'currentId' => Async::currentId(),
            'driverName' => $this->db->driverName(),
            'dbClass' => $this->optionB->backingClass(),
            'requestTag' => (string) Context::get('request_tag', ''),
        ];
    }

    /** @return array{all: array<string, mixed>, mapped: array<int, int>} */
    #[Get('/fanout')]
    public function fanout(): array
    {
        return Async::timeout(2.0, static function (): array {
            $all = Async::all([
                'serviceA' => static fn (): string => self::probeService('a'),
                'serviceB' => static fn (): string => self::probeService('b'),
            ]);
            $mapped = Async::map(
                [1, 2, 3, 4, 5],
                static function (int $n): int {
                    Async::sleep(0.01);

                    return $n * $n;
                },
                concurrency: 3,
            );

            return ['all' => $all, 'mapped' => $mapped];
        });
    }

    private static function probeService(string $name): string
    {
        Async::sleep(0.02);

        return 'ok-' . $name;
    }

    /** @return array{results: array<string, string>, channel: list<string>, cancelled: bool} */
    #[Get('/workflow')]
    public function workflow(): array
    {
        $semaphore = new Semaphore(2);
        $channel = new Channel(2);
        $token = new CancellationToken();

        $results = TaskGroup::run(static function (TaskGroup $group) use ($semaphore, $channel): void {
            $group->spawn(static fn (CancellationToken $t): string => $semaphore->run(static function () use ($channel): string {
                $channel->push('step-1');

                return 'done-1';
            }), 'first');
            $group->spawn(static fn (CancellationToken $t): string => $semaphore->run(static function () use ($channel): string {
                $channel->push('step-2');

                return 'done-2';
            }), 'second');
        }, parent: $token);

        $messages = [];
        while (!$channel->isEmpty()) {
            $value = $channel->pop();
            if (is_string($value)) {
                $messages[] = $value;
            }
        }
        $channel->close();

        return [
            'results' => $results,
            'channel' => $messages,
            'cancelled' => $token->isCancelled(),
        ];
    }

    /** @return list<array<string, mixed>> */
    #[Get('/notes')]
    public function listNotes(): array
    {
        $this->ensureSchema();

        return $this->db->fetchAll('SELECT id, body FROM notes ORDER BY id');
    }

    /** @return array{id: int, body: string} */
    #[Post('/notes')]
    #[Returns(201)]
    public function createNote(CreateNoteDto $body): array
    {
        $this->ensureSchema();

        return $this->db->transaction(static function (Database $tx) use ($body): array {
            $id = (int) $tx->insert('INSERT INTO notes (body) VALUES (?)', [$body->body]);

            return ['id' => $id, 'body' => $body->body];
        });
    }

    private function ensureSchema(): void
    {
        if ($this->schemaReady) {
            return;
        }
        $this->db->execute('CREATE TABLE IF NOT EXISTS notes (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT NOT NULL)');
        $this->schemaReady = true;
    }
}
