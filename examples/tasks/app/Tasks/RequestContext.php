<?php

declare(strict_types=1);

namespace Example\Tasks\Tasks;

use Stride\Attributes\Provider;
use Stride\Http\Request;

#[Provider(scope: 'request')]
final class RequestContext
{
    public function __construct(private readonly Request $request) {}

    public function requestId(): string
    {
        return $this->request->header('x-request-id') ?? '-';
    }
}
