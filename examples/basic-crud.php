<?php

declare(strict_types=1);

// examples/basic-crud.php
// Demonstrates basic CRUD operations with DTOs, validation, and routing

namespace App;

use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Post;
use Stride\Attributes\Put;
use Stride\Attributes\Delete;
use Stride\Attributes\Body;
use Stride\Attributes\Query;
use Stride\Attributes\Name;
use Stride\Validation\Attributes\Min;
use Stride\Validation\Attributes\MaxLength;
use Stride\Validation\Attributes\Email;

final class UserDto
{
  public function __construct(
  public readonly string $name,
  public readonly string $email,
  #[Min(18)]
  public readonly int $age,
  ) {}
}

#[Controller]
final class UserController
{
  private array $users = [];
  private int $nextId = 1;

  #[Get('/users', name: 'list_users')]
  public function list(#[Query('page')] int $page = 1): array
  {
  return ['users' => array_values($this->users), 'page' => $page];
  }

  #[Get('/users/{id:int}', name: 'get_user')]
  public function show(int $id): ?array
  {
  return $this->users[$id] ?? null;
  }

  #[Post('/users', name: 'create_user')]
  public function create(#[Body] UserDto $user): array
  {
  $id = $this->nextId++;
  $this->users[$id] = ['id' => $id, ...$user];

  return ['id' => $id, ...$user];
  }

  #[Put('/users/{id:int}', name: 'update_user')]
  public function update(int $id, #[Body] UserDto $user): ?array
  {
  if (!isset($this->users[$id])) {
  return null;
  }

  $this->users[$id] = ['id' => $id, ...$user];

  return $this->users[$id];
  }

  #[Delete('/users/{id:int}', name: 'delete_user')]
  public function delete(int $id): bool
  {
  if (!isset($this->users[$id])) {
  return false;
  }

  unset($this->users[$id]);

  return true;
  }
}
