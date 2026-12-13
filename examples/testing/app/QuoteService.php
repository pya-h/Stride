<?php

declare(strict_types=1);

namespace Example\Testing;

use Stride\Http\HttpException;

final class QuoteService
{
    /** @var array<int, array{id: int, author: string, text: string}> */
    private array $quotes = [
        1 => ['id' => 1, 'author' => 'Edsger Dijkstra', 'text' => 'Simplicity is prerequisite for reliability.'],
        2 => ['id' => 2, 'author' => 'Brian Kernighan', 'text' => 'Controlling complexity is the essence of computer programming.'],
        3 => ['id' => 3, 'author' => 'Alan Kay', 'text' => 'The best way to predict the future is to invent it.'],
    ];

    private int $nextId = 4;

    /** @return list<array{id: int, author: string, text: string}> */
    public function all(): array
    {
        return array_values($this->quotes);
    }

    /** @return array{id: int, author: string, text: string} */
    public function find(int $id): array
    {
        return $this->quotes[$id] ?? throw new HttpException(404, 'Quote ' . $id . ' was not found.', 'quote_not_found');
    }

    /** @return array{id: int, author: string, text: string} */
    public function add(string $author, string $text): array
    {
        $id = $this->nextId++;
        $this->quotes[$id] = ['id' => $id, 'author' => $author, 'text' => $text];

        return $this->quotes[$id];
    }

    public function remove(int $id): void
    {
        if (!isset($this->quotes[$id])) {
            throw new HttpException(404, 'Quote ' . $id . ' was not found.', 'quote_not_found');
        }
        unset($this->quotes[$id]);
    }
}
