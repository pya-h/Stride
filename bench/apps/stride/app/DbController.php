<?php

declare(strict_types=1);

namespace Bench\Stride;

use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Post;
use Stride\Attributes\Returns;
use Stride\Http\HttpException;

#[Controller('/db')]
final class DbController
{
    public function __construct(private readonly UserStore $users)
    {
    }

    #[Get('/user/{id:int}')]
    public function show(int $id): array
    {
        $user = $this->users->find($id);
        if ($user === null) {
            throw new HttpException(404, 'User not found.', 'user_not_found');
        }

        return $user;
    }

    /** @return list<array{id:int, name:string, email:string, age:int}> */
    #[Get('/users')]
    public function index(int $n = 10): array
    {
        return $this->users->first($n);
    }

    #[Post('/users')]
    #[Returns(201)]
    public function create(CreateUserDto $dto): array
    {
        return $this->users->create($dto->name, $dto->email, $dto->age);
    }
}
