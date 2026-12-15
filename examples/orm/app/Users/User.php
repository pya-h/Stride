<?php

declare(strict_types=1);

namespace Example\Orm\Users;

use Stride\Orm\Attributes\Column;
use Stride\Orm\Attributes\CreatedAt;
use Stride\Orm\Attributes\Entity;
use Stride\Orm\Attributes\Id;
use Stride\Orm\Attributes\OneToMany;
use Stride\Orm\Attributes\UpdatedAt;

#[Entity]
final class User
{
    #[Id]
    public ?int $id = null;

    #[Column(length: 100)]
    public string $name = '';

    #[Column(unique: true)]
    public string $email = '';

    #[Column]
    public int $age = 18;

    /** @var list<Post> */
    #[OneToMany(target: Post::class, mappedBy: 'author')]
    public array $posts = [];

    #[CreatedAt]
    public ?string $created_at = null;

    #[UpdatedAt]
    public ?string $updated_at = null;
}
