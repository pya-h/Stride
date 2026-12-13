<?php

declare(strict_types=1);

namespace Stride;

use Stride\Config\Env;

if (!function_exists('Stride\\env')) {
    function env(string $key, mixed $default = null): mixed
    {
        return Env::get($key, $default);
    }
}
