<?php

declare(strict_types=1);

namespace Example\Queue;

use Stride\Attributes\Controller;
use Stride\Attributes\Post;

#[Controller('/jobs')]
final class QueueController
{
    public function __construct(private readonly QueueDispatcher $queue) {}

    #[Post('/welcome/{userId:int}')]
    public function welcome(int $userId): array
    {
        $id = $this->queue->dispatch(new SendWelcomeEmail($userId, 'user' . $userId . '@example.test'));

        return ['queued' => true, 'id' => $id];
    }
}
