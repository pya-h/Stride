<?php

declare(strict_types=1);

namespace App\Users;

final class InMemoryUserRepository implements UserRepository
{
    /** @var list<array{id:int,name:string,email:string,age:int}> */
    private array $users = [];

    private int $nextId = 1;

    public function all(): array
    {
        return $this->users;
    }

    public function find(int $id): ?array
    {
        foreach ($this->users as $user) {
            if ($user['id'] === $id) {
                return $user;
            }
        }

        return null;
    }

    public function add(string $name, string $email, int $age): array
    {
        $user = [
            'id' => $this->nextId++,
            'name' => $name,
            'email' => $email,
            'age' => $age,
        ];
        $this->users[] = $user;

        return $user;
    }

    public function emailExists(string $email): bool
    {
        foreach ($this->users as $user) {
            if (strcasecmp($user['email'], $email) === 0) {
                return true;
            }
        }

        return false;
    }
}
