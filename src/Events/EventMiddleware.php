<?php

declare(strict_types=1);

namespace Stride\Events;

use Closure;

interface EventMiddleware
{
    /** @param Closure(object): void $next */
    public function handle(object $event, Closure $next): void;
}
