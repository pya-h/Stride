<?php

declare(strict_types=1);

namespace Stride\Events;

use Closure;

interface QueryMiddleware
{
    /** @param Closure(object): mixed $next */
    public function handle(object $query, Closure $next): mixed;
}
