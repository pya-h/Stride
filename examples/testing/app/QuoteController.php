<?php

declare(strict_types=1);

namespace Example\Testing;

use Stride\Attributes\Body;
use Stride\Attributes\Controller;
use Stride\Attributes\Delete;
use Stride\Attributes\Get;
use Stride\Attributes\Post;
use Stride\Attributes\Response;

#[Controller('/quotes')]
final class QuoteController
{
    public function __construct(private readonly QuoteService $quotes) {}

    #[Get('')]
    public function index(): array
    {
        return ['data' => $this->quotes->all()];
    }

    #[Get('/{id:int}')]
    public function show(int $id): array
    {
        return $this->quotes->find($id);
    }

    #[Post('')]
    #[Response(201, QuoteDto::class)]
    public function create(#[Body] CreateQuoteDto $dto): array
    {
        return $this->quotes->add($dto->author, $dto->text);
    }

    #[Delete('/{id:int}')]
    #[Response(204)]
    public function destroy(int $id): null
    {
        $this->quotes->remove($id);

        return null;
    }
}
