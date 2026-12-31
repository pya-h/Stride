<?php

declare(strict_types=1);

use Stride\HttpClient\Codegen\HttpClientGenerator;
use Stride\HttpClient\Codegen\TypeScriptHttpClientGenerator;

use function Stride\Tests\assertContains;
use function Stride\Tests\assertNotContains;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\tempDirectory;
use function Stride\Tests\test;

test('http client: generator emits lintable typed DTO and client files', function (): void {
    $document = [
        'openapi' => '3.1.0',
        'paths' => [
            '/users/{id}' => [
                'parameters' => [[
                    'name' => 'id',
                    'in' => 'path',
                    'required' => true,
                    'schema' => ['type' => 'integer'],
                ]],
                'get' => [
                    'operationId' => 'users.show',
                    'responses' => [
                        '200' => [
                            'content' => ['application/json' => [
                                'schema' => ['$ref' => '#/components/schemas/User'],
                            ]],
                        ],
                    ],
                ],
            ],
        ],
        'components' => [
            'schemas' => [
                'User' => [
                    'type' => 'object',
                    'required' => ['id', 'name'],
                    'properties' => [
                        'id' => ['type' => 'integer'],
                        'name' => ['type' => 'string'],
                    ],
                ],
            ],
        ],
    ];

    $root = tempDirectory('http-client');
    $files = (new HttpClientGenerator())->generate($document, 'App\\Generated');
    foreach ($files as $relative => $source) {
        $path = $root . '/' . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $source);
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($path) . ' 2>&1', $output, $status);
        assertSame(0, $status, implode("\n", $output));
        $output = [];
    }

    assertContains('public function users_show', implode("\n", $files));
});

test('http client: TypeScript generator emits fetch and axios operation clients', function (): void {
    $document = [
        'openapi' => '3.1.0',
        'paths' => [
            '/users/{id}' => [
                'parameters' => [[
                    'name' => 'id',
                    'in' => 'path',
                    'required' => true,
                    'schema' => ['type' => 'integer'],
                ]],
                'get' => [
                    'operationId' => 'users.show',
                    'responses' => [
                        '200' => [
                            'content' => ['application/json' => [
                                'schema' => ['$ref' => '#/components/schemas/User'],
                            ]],
                        ],
                    ],
                ],
            ],
        ],
        'components' => [
            'schemas' => [
                'User' => [
                    'type' => 'object',
                    'required' => ['id'],
                    'properties' => ['id' => ['type' => 'integer']],
                ],
            ],
        ],
    ];

    $fetch = (new TypeScriptHttpClientGenerator())->generate($document, 'fetch')['api.ts'];
    assertContains('export interface User', $fetch);
    assertContains('createFetchTransport', $fetch);
    assertContains('globalThis.fetch.bind(globalThis)', $fetch);
    assertContains('usersShow', $fetch);
    assertContains('encodeURIComponent', $fetch);

    $axios = (new TypeScriptHttpClientGenerator())->generate($document, 'axios')['api.ts'];
    assertContains('createAxiosTransport', $axios);
});

test('http client: TypeScript generator adds JSON content type and rejects browser cookie parameters', function (): void {
    $document = [
        'openapi' => '3.1.0',
        'paths' => [
            '/things' => [
                'post' => [
                    'operationId' => 'createThing',
                    'requestBody' => [
                        'required' => true,
                        'content' => [
                            'application/json' => ['schema' => ['type' => 'object']],
                        ],
                    ],
                    'responses' => ['204' => ['description' => 'ok']],
                ],
            ],
        ],
    ];

    $source = (new TypeScriptHttpClientGenerator())->generate($document)['api.ts'];
    assertContains("headers['Content-Type'] = 'application/json'", $source);
    assertContains("key.toLowerCase() === 'content-type'", $source);

    $document['paths']['/things']['post']['parameters'] = [[
        'name' => 'session',
        'in' => 'cookie',
        'required' => true,
        'schema' => ['type' => 'string'],
    ]];
    assertThrows(\InvalidArgumentException::class, static function () use ($document): void {
        (new TypeScriptHttpClientGenerator())->generate($document);
    });
});

test('http client: generator binds DTO request bodies and optional query/header parameters', function (): void {
    $document = [
        'openapi' => '3.1.0',
        'paths' => [
            '/things' => [
                'post' => [
                    'operationId' => 'createThing',
                    'requestBody' => [
                        'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/User']]],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
            '/things/{id}' => [
                'get' => [
                    'operationId' => 'getThing',
                    'parameters' => [
                        ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        ['name' => 'verbose', 'in' => 'query', 'required' => false, 'schema' => ['type' => 'boolean']],
                        ['name' => 'X-Trace', 'in' => 'header', 'required' => false, 'schema' => ['type' => 'string']],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ],
        'components' => [
            'schemas' => [
                'User' => [
                    'type' => 'object',
                    'required' => ['id'],
                    'properties' => ['id' => ['type' => 'integer']],
                ],
            ],
        ],
    ];
    $files = (new HttpClientGenerator())->generate($document, 'App\\Generated');
    $client = implode("\n", $files);
    assertContains('public function createThing(?User $body = null): mixed', $client);
    assertContains('public function getThing(int $id, ?bool $verbose = null, ?string $x_Trace = null): mixed', $client);
});


test('http client: TypeScript generator rejects unsupported schemas', function (): void {
    $document = [
        'openapi' => '3.1.0',
        'paths' => [],
        'components' => [
            'schemas' => [
                'Choice' => ['oneOf' => [['type' => 'string'], ['type' => 'integer']]],
            ],
        ],
    ];

    $failed = false;
    try {
        (new TypeScriptHttpClientGenerator())->generate($document);
    } catch (InvalidArgumentException) {
        $failed = true;
    }
    assertSame(true, $failed);
});

test('http client: generated PHP DTO fromArray tolerates omitted optional fields', function (): void {
    $document = [
        'openapi' => '3.1.0',
        'paths' => [],
        'components' => ['schemas' => ['User' => [
            'type' => 'object',
            'required' => ['id'],
            'properties' => [
                'id' => ['type' => 'integer'],
                'email' => ['type' => 'string'],
            ],
        ]]],
    ];
    $files = (new HttpClientGenerator())->generate($document, 'Stride\\Tests\\Fixture\\HttpClientOptional');
    assertContains("(\$data['email'] ?? null)", $files['Dtos/User.php']);

    $root = tempDirectory('http-client-optional');
    $path = $root . '/User.php';
    file_put_contents($path, $files['Dtos/User.php']);
    require_once $path;
    $class = 'Stride\\Tests\\Fixture\\HttpClientOptional\\User';

    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        throw new \ErrorException($message, 0, $severity, $file, $line);
    });
    try {
        $user = $class::fromArray(['id' => 9]);
        assertSame(9, $user->id);
        assertSame(null, $user->email);
    } finally {
        restore_error_handler();
    }
});

test('http client: TypeScript generator forces path parameters required and avoids helper type names', function (): void {
    $document = [
        'openapi' => '3.1.0',
        'paths' => ['/things/{id}' => ['get' => [
            'operationId' => 'show',
            'parameters' => [
                ['name' => 'id', 'in' => 'path', 'required' => false, 'schema' => ['type' => 'integer']],
                ['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string']],
            ],
            'responses' => ['204' => ['description' => 'ok']],
        ]]],
        'components' => ['schemas' => [
            'TransportRequest' => [
                'type' => 'object',
                'required' => ['id'],
                'properties' => ['id' => ['type' => 'integer']],
            ],
            'ShowParams' => [
                'type' => 'object',
                'required' => ['id'],
                'properties' => ['id' => ['type' => 'integer']],
            ],
            'Record' => [
                'type' => 'object',
                'required' => ['id'],
                'properties' => ['id' => ['type' => 'integer']],
            ],
        ]],
    ];

    $source = (new TypeScriptHttpClientGenerator())->generate($document)['api.ts'];
    assertContains('export interface TransportRequest {', $source);
    assertContains('export interface TransportRequest2', $source);
    assertContains('export interface ShowParams', $source);
    assertContains('export interface ShowParams2', $source);
    assertContains('export interface Record2', $source);
    assertContains('  id: number;', $source);
    assertNotContains('id?: number', $source);
    assertContains('show: async (params: ShowParams2)', $source);
});

test('http client: TypeScript generator rejects unsupported path, header and query parameter schemas', function (): void {
    $base = [
        'openapi' => '3.1.0',
        'paths' => ['/things' => ['get' => [
            'operationId' => 'getThing',
            'parameters' => [],
            'responses' => ['200' => ['description' => 'ok']],
        ]]],
        'components' => ['schemas' => [
            'ObjectAlias' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer']],
            ],
        ]],
    ];
    $cases = [
        [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]], 'path'],
        [['name' => 'X-Data', 'in' => 'header', 'schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]], 'header'],
        [['name' => 'filter', 'in' => 'query', 'schema' => ['type' => 'object', 'properties' => ['id' => ['type' => 'integer']]]], 'query'],
        [['name' => 'filter', 'in' => 'query', 'schema' => ['$ref' => '#/components/schemas/ObjectAlias']], 'query'],
        [['name' => 'tags', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'array', 'items' => ['type' => 'string']]]], 'query'],
        [['name' => 'tags', 'in' => 'query', 'schema' => ['type' => 'array']], 'query'],
    ];
    foreach ($cases as [$parameter, $location]) {
        $document = $base;
        $document['paths']['/things']['get']['parameters'] = [$parameter];
        $error = assertThrows(\InvalidArgumentException::class, static function () use ($document): void {
            (new TypeScriptHttpClientGenerator())->generate($document);
        });
        assertContains($location, $error->getMessage());
    }
});

test('http client: generated PHP client appends query parameters and serializes DTO arrays', function (): void {
    $document = [
        'openapi' => '3.1.0',
        'paths' => [
            '/items' => [
                'post' => [
                    'operationId' => 'createItems',
                    'parameters' => [
                        ['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string']],
                        ['name' => 'tag', 'in' => 'query', 'schema' => ['type' => 'array', 'items' => ['type' => 'string']]],
                    ],
                    'requestBody' => [
                        'required' => true,
                        'content' => ['application/json' => [
                            'schema' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Item']],
                        ]],
                    ],
                    'responses' => ['200' => ['description' => 'ok']],
                ],
            ],
        ],
        'components' => ['schemas' => [
            'Item' => [
                'type' => 'object',
                'required' => ['name'],
                'properties' => ['name' => ['type' => 'string']],
            ],
        ]],
    ];

    $files = (new HttpClientGenerator())->generate($document, 'App\\HttpRegTest');
    assertContains("str_contains(\$uri, '?') ? '&' : '?'", $files['ApiClient.php']);
    assertContains('toArray()', $files['ApiClient.php']);
    assertContains('private function send(', $files['ApiClient.php']);

    $dir = tempDirectory('http-client-query-exec');
    foreach ($files as $rel => $src) {
        $path = $dir . '/' . $rel;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $src);
    }
    require_once $dir . '/HttpClientException.php';
    require_once $dir . '/Dtos/Item.php';
    require_once $dir . '/ApiClient.php';

    $captured = [];
    /** @var class-string $clientClass */
    $clientClass = sprintf('%s\\ApiClient', 'App\\HttpRegTest');
    /** @var class-string $itemClass */
    $itemClass = sprintf('%s\\Item', 'App\\HttpRegTest');
    $client = new $clientClass('https://api.test', static function (string $method, string $uri, array $headers, mixed $body) use (&$captured): array {
        $captured = ['method' => $method, 'uri' => $uri, 'body' => $body];

        return ['status' => 200, 'headers' => [], 'body' => null];
    });
    $createItems = [$client, 'createItems'];
    if (!is_callable($createItems)) {
        throw new RuntimeException('Expected createItems() to be callable.');
    }
    $createItems([new $itemClass('book')], 'hello world', ['a', 'b']);
    assertSame('https://api.test/items?q=hello%20world&tag=a&tag=b', $captured['uri']);
    assertSame([['name' => 'book']], $captured['body']);
});

test('http client: TypeScript generator handles empty schema and normalizes path slash', function (): void {
    $document = [
        'openapi' => '3.1.0',
        'paths' => [
            'ping' => [
                'get' => [
                    'operationId' => 'ping',
                    'responses' => ['200' => [
                        'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/AnyVal']]],
                    ]],
                ],
            ],
        ],
        'components' => ['schemas' => [
            'AnyVal' => [],
        ]],
    ];

    $ts = (new TypeScriptHttpClientGenerator())->generate($document)['api.ts'];
    assertContains('export type AnyVal = unknown;', $ts);
    assertContains('"/ping"', $ts);
});
