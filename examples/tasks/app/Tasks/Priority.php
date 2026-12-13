<?php

declare(strict_types=1);

namespace Example\Tasks\Tasks;

enum Priority: string
{
    case Low = 'low';
    case Medium = 'medium';
    case High = 'high';
}
