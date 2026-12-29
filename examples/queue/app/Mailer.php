<?php

declare(strict_types=1);

namespace Example\Queue;

interface Mailer
{
    public function sendWelcome(int $userId, string $email): void;
}
