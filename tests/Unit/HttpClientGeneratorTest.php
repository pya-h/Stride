<?php

declare(strict_types=1);

use Stride\HttpClient\Codegen\HttpClientGenerator;
use Stride\HttpClient\Codegen\TypeScriptHttpClientGenerator;

use function Stride\Tests\assertContains;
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
