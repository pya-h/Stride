<?php

declare(strict_types=1);

namespace Example\Hello;

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('/')]
final class GreetingController
{
    #[Get('')]
    public function index(): array
    {
        return ['message' => 'Hello, Stride!'];
    }

    #[Get('/hello/{name}')]
    public function hello(string $name): array
    {
        return ['message' => 'Hello, ' . $name . '!'];
    }

    #[Get('/square/{n:int}')]
    public function square(int $n): array
    {
        return ['n' => $n, 'square' => $n * $n];
    }

    #[Get('/greet')]
    public function greet(string $name = 'world', int $times = 1): array
    {
        return ['message' => str_repeat('Hello, ' . $name . '! ', max(1, $times))];
    }
}
