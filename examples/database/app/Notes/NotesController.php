<?php

declare(strict_types=1);

namespace Example\Database\Notes;

use Stride\Attributes\Body;
use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Post;
use Stride\Attributes\Response;

#[Controller('/notes')]
final class NotesController
{
    public function __construct(private readonly NoteStore $notes)
    {
    }

    /** @return list<array{id:int, body:string}> */
    #[Get('/')]
    public function index(): array
    {
        return $this->notes->all();
    }

    /** @return array{id:int, body:string} */
    #[Post('/')]
    #[Response(201)]
    public function store(#[Body] CreateNoteDto $body): array
    {
        return $this->notes->add($body->body);
    }
}
