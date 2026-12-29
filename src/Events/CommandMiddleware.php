<?php

declare(strict_types=1);

namespace Stride\Events;

use Closure;

interface CommandMiddleware
{
    /** @param Closure(object): mixed $next */
    public function handle(object $command, Closure $next): mixed;
}
