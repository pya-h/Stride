<?php

declare(strict_types=1);

namespace Stride\Compiler;

final class RouteDefinition
{
    /** @var list<RouteParam> */
    public array $params = [];

    /** @var list<HandlerBinding> */
    public array $bindings = [];

    /** @var list<string> */
    public array $middleware = [];

    /** @var list<ThrowMapping> */
    public array $throws = [];

    public ?ResponseContract $response = null;
    public ?CacheMetadata $cache = null;
    public ?DeprecatedMetadata $deprecated = null;

    public function __construct(
        public int $id,
        public string $method,
        public string $path,
        public string $shape,
        public string $controller,
        public string $handler,
        public ?string $name = null,
        public ?string $version = null,
        public ?string $returnType = null,
        public ?string $file = null,
        public ?int $line = null,
    ) {}
}
