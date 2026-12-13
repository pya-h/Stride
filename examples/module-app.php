<?php

declare(strict_types=1);

// examples/module-app.php
// Demonstrates modules, dependency injection, and service bindings

namespace App;

use Stride\Attributes\Module;
use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Provider;
use Stride\Attributes\Name;

interface UserRepository
{
  public function find(int $id): ?array;
  public function all(): array;
}

#[Provider]
final class InMemoryUserRepository implements UserRepository
{
  private array $data = [
  1 => ['id' => 1, 'name' => 'Alice', 'email' => 'alice@example.com'],
  2 => ['id' => 2, 'name' => 'Bob', 'email' => 'bob@example.com'],
  ];

  public function find(int $id): ?array
  {
  return $this->data[$id] ?? null;
  }

  public function all(): array
  {
  return array_values($this->data);
  }
}

#[Controller]
final class ApiUserController
{
  public function __construct(private readonly UserRepository $users)
  {
  }

  #[Get('/api/users', name: 'api_users_list')]
  public function list(): array
  {
  return ['data' => $this->users->all()];
  }

  #[Get('/api/users/{id:int}', name: 'api_user_show')]
  public function show(int $id): array
  {
  $user = $this->users->find($id);
  if ($user === null) {
  return ['error' => 'not_found'];
  }

  return ['data' => $user];
  }
}

#[Module(
controllers: [ApiUserController::class],
providers: [InMemoryUserRepository::class],
bindings: [UserRepository::class => InMemoryUserRepository::class],
)]
final class AppModule
{
}
