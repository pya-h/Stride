<?php

declare(strict_types=1);

namespace Example\Env;

use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Config\Config;

#[Controller('/env')]
final class EnvController
{
    public function __construct(private readonly Config $config)
    {
    }

    #[Get('')]
    public function show(): array
    {
        return [
            'app' => [
                'name' => Env::app()->name(),
                'debug' => Env::app()->debug(),
            ],
            'http' => [
                'port' => Env::httpPort(),
                'maxBodyBytes' => Env::http()->maxBodyBytes(),
            ],
            'rate' => Env::rate(),
            'launched' => Env::launched()->format('Y-m-d'),
            'featurePreview' => Env::featurePreview(),
            'database' => [
                'host' => Env::database()->host(),
                'port' => Env::database()->port(),
                'name' => Env::database()->name(),
            ],
            'config' => [
                'name' => $this->config->string('name'),
                'debug' => $this->config->bool('debug'),
                'maxBodyBytes' => $this->config->int('http.max_body_bytes'),
            ],
        ];
    }

    #[Get('/types')]
    public function types(): array
    {
        return [
            'name' => get_debug_type(Env::app()->name()),
            'debug' => get_debug_type(Env::app()->debug()),
            'httpPort' => get_debug_type(Env::httpPort()),
            'maxBodyBytes' => get_debug_type(Env::http()->maxBodyBytes()),
            'rate' => get_debug_type(Env::rate()),
            'launched' => get_debug_type(Env::launched()),
            'featurePreview' => get_debug_type(Env::featurePreview()),
            'port' => get_debug_type(Env::database()->port()),
        ];
    }
}
