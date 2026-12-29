<?php

declare(strict_types=1);

namespace Example\Queue;

use Stride\Queue\Attributes\Job;

#[Job(tries: 3, backoff: [2, 10, 30], queue: 'mail')]
final readonly class SendWelcomeEmail
{
    public function __construct(
        public int $userId,
        public string $email,
    ) {}

    public function handle(Mailer $mailer): void
    {
        $mailer->sendWelcome($this->userId, $this->email);
    }
}
