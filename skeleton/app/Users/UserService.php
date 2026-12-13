<?php

declare(strict_types=1);

namespace App\Users;

use Stride\Http\HttpException;

final class UserService
{
    public function __construct(private readonly UserRepository $users) {}

    /** @return array{page:int, items:list<array{id:int,name:string,email:string,age:int}>} */
    public function search(string $q = '', int $page = 1): array
    {
        $page = max(1, $page);
        $matches = array_values(array_filter(
            $this->users->all(),
            static fn (array $user): bool => $q === '' || str_contains(strtolower($user['name']), strtolower($q)),
        ));

        return [
            'page' => $page,
            'items' => array_slice($matches, ($page - 1) * 20, 20),
        ];
    }

    /** @return array{id:int,name:string,email:string,age:int} */
    public function findOrFail(int $id): array
    {
        $user = $this->users->find($id);
        if ($user === null) {
            throw new HttpException(404, 'User not found.', 'user_not_found');
        }

        return $user;
    }

    /** @return array{id:int,name:string,email:string,age:int} */
    public function create(CreateUserDto $dto): array
    {
        if ($this->users->emailExists($dto->email)) {
            throw new EmailAlreadyUsed('That email is already registered.');
        }

        return $this->users->add($dto->name, $dto->email, $dto->age);
    }
}
