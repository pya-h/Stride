<?php

declare(strict_types=1);

namespace Example\Queue;

use Stride\Attributes\Provider;

#[Provider]
final class ConsoleMailer implements Mailer
{
    public function sendWelcome(int $userId, string $email): void
    {
        fwrite(STDOUT, 'welcome email sent to user ' . $userId . ' at ' . $email . "\n");
    }
}
