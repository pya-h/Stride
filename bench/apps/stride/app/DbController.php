<?php

declare(strict_types=1);

namespace Bench\Stride;

use Stride\Attributes\Body;
use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Post;
use Stride\Attributes\Response;
use Stride\Http\HttpException;
use Stride\Http\Response as HttpResponse;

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
    #[Response(201)]
    public function create(#[Body] CreateUserDto $dto): HttpResponse
    {
        return HttpResponse::json($this->users->create($dto->name, $dto->email, $dto->age), 201);
    }
}
