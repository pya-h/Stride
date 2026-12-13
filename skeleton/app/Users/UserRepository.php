<?php

declare(strict_types=1);

namespace App\Users;

/**
 * @phpstan-type User array{id:int,name:string,email:string,age:int}
 */
interface UserRepository
{
    /** @return list<array{id:int,name:string,email:string,age:int}> */
    public function all(): array;

    /** @return array{id:int,name:string,email:string,age:int}|null */
    public function find(int $id): ?array;

    /** @return array{id:int,name:string,email:string,age:int} */
    public function add(string $name, string $email, int $age): array;

    public function emailExists(string $email): bool;
}
