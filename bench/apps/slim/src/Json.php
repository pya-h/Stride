<?php

declare(strict_types=1);

namespace Bench\Slim;

use Psr\Http\Message\ResponseInterface;

final class Json
{
    public static function respond(ResponseInterface $response, mixed $data, int $status = 200): ResponseInterface
    {
        $response->getBody()->write((string) json_encode($data, JSON_UNESCAPED_SLASHES));

        return $response->withStatus($status)->withHeader('Content-Type', 'application/json');
    }
}
