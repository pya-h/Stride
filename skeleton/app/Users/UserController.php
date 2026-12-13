<?php

declare(strict_types=1);

namespace App\Users;

use App\Http\Middleware\RequireApiKey;
use Stride\Attributes\Body;
use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Middleware;
use Stride\Attributes\Name;
use Stride\Attributes\Post;
use Stride\Attributes\Response;
use Stride\Attributes\Throws;
use Stride\Http\Response as HttpResponse;

#[Controller('/users')]
final class UserController
{
    public function __construct(private readonly UserService $users) {}

    #[Get('')]
    #[Name('users.index')]
    public function index(string $q = '', int $page = 1): array
    {
        return $this->users->search($q, $page);
    }

    #[Get('/me')]
    #[Name('users.me')]
    #[Middleware(RequireApiKey::class)]
    public function me(CurrentUser $user): array
    {
        return ['id' => $user->id()];
    }

    #[Get('/{id:int}')]
    #[Name('users.show')]
    #[Response(200, UserDto::class)]
    public function show(int $id): array
    {
        return $this->users->findOrFail($id);
    }

    #[Post('')]
    #[Name('users.create')]
    #[Response(201, UserDto::class)]
    #[Throws(EmailAlreadyUsed::class, 409)]
    public function create(#[Body] CreateUserDto $dto): HttpResponse
    {
        return HttpResponse::json($this->users->create($dto), 201);
    }
}
