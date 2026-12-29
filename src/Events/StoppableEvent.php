<?php

declare(strict_types=1);

namespace Stride\Events;

interface StoppableEvent
{
    public function isPropagationStopped(): bool;
}
