<?php

declare(strict_types=1);

namespace Example\Database\Notes;

use Stride\Db\Database;

final class NoteStore
{
    private bool $ready = false;

    public function __construct(private readonly Database $db)
    {
    }

    /** @return list<array{id:int, body:string}> */
    public function all(): array
    {
        $this->ensure();

        /** @var list<array{id:int, body:string}> */
        return $this->db->fetchAll('SELECT id, body FROM notes ORDER BY id');
    }

    /** @return array{id:int, body:string} */
    public function add(string $body): array
    {
        $this->ensure();
        $id = (int) $this->db->insert('INSERT INTO notes (body) VALUES (?)', [$body]);

        return ['id' => $id, 'body' => $body];
    }

    private function ensure(): void
    {
        if ($this->ready) {
            return;
        }
        $this->db->execute('CREATE TABLE IF NOT EXISTS notes (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT NOT NULL)');
        $this->ready = true;
    }
}
