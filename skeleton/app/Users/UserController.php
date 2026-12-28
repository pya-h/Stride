<?php

declare(strict_types=1);

namespace App\Users;

use App\Http\Middleware\RequireApiKey;
use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Middleware;
use Stride\Attributes\Post;
use Stride\Attributes\Returns;
use Stride\Attributes\Throws;

#[Controller('/users')]
final class UserController
{
    public function __construct(private readonly UserService $users) {}

    #[Get]
    public function index(string $q = '', int $page = 1): array
    {
        return $this->users->search($q, $page);
    }

    #[Get('/me')]
    #[Middleware(RequireApiKey::class)]
    public function me(CurrentUser $user): array
    {
        return ['id' => $user->id()];
    }

    #[Get('/{id:int}')]
    #[Returns(200, UserDto::class)]
    public function show(int $id): array
    {
        return $this->users->findOrFail($id);
    }

    #[Post]
    #[Returns(201, UserDto::class)]
    #[Throws(EmailAlreadyUsed::class, 409)]
    public function create(CreateUserDto $dto): array
    {
        return $this->users->create($dto);
    }
}
