<?php

declare(strict_types=1);

namespace Example\Database\Notes;

use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Post;
use Stride\Attributes\Returns;

#[Controller('/notes')]
final class NotesController
{
    public function __construct(private readonly NoteStore $notes)
    {
    }

    /** @return list<array{id:int, body:string}> */
    #[Get]
    public function index(): array
    {
        return $this->notes->all();
    }

    /** @return array{id:int, body:string} */
    #[Post]
    #[Returns(201)]
    public function store(CreateNoteDto $body): array
    {
        return $this->notes->add($body->body);
    }
}
