<?php

declare(strict_types=1);

namespace Stride\Attributes;

interface RouteVerb
{
    public function path(): string;
}
