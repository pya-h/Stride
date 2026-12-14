<?php

declare(strict_types=1);

namespace Bench\Stride;

use Stride\Db\Database;

final class UserStore
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return array{id:int, name:string, email:string, age:int}|null */
    public function find(int $id): ?array
    {
        $row = $this->db->fetchOne('SELECT id, name, email, age FROM users WHERE id = ?', [$id]);
        if ($row === null) {
            return null;
        }

        return self::row($row);
    }

    /** @return list<array{id:int, name:string, email:string, age:int}> */
    public function first(int $n): array
    {
        $n = max(1, min(100, $n));
        $rows = [];
        for ($id = 1; $id <= $n; $id++) {
            $row = $this->find($id);
            if ($row !== null) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /** @return array{id:int, name:string, email:string, age:int} */
    public function create(string $name, string $email, int $age): array
    {
        return $this->db->transaction(function (Database $db) use ($name, $email, $age): array {
            $id = (int) $db->insert('INSERT INTO users (name, email, age) VALUES (?, ?, ?)', [$name, $email, $age]);

            return ['id' => $id, 'name' => $name, 'email' => $email, 'age' => $age];
        });
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id:int, name:string, email:string, age:int}
     */
    private static function row(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'email' => (string) $row['email'],
            'age' => (int) $row['age'],
        ];
    }
}
