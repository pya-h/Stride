<?php

declare(strict_types=1);

namespace Example\Orm\Users;

use Stride\Orm\Attributes\Column;
use Stride\Orm\Attributes\Entity;
use Stride\Orm\Attributes\Id;
use Stride\Orm\Attributes\ManyToOne;

#[Entity]
final class Post
{
    #[Id]
    public ?int $id = null;

    #[Column(length: 200)]
    public string $title = '';

    #[ManyToOne(target: User::class)]
    public ?User $author = null;
}
