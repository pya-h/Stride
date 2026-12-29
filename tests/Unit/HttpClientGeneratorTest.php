<?php

declare(strict_types=1);

use Stride\HttpClient\Codegen\HttpClientGenerator;
use Stride\HttpClient\Codegen\TypeScriptHttpClientGenerator;

use function Stride\Tests\assertContains;
use function Stride\Tests\assertSame;
use function Stride\Tests\tempDirectory;
use function Stride\Tests\test;

test('http client: generator emits lintable typed DTO and client files', function (): void {
    $document = [
        'openapi' => '3.1.0',
        'paths' => [
            '/users/{id}' => [
                'get' => [
                    'operationId' => 'users.show',
                    'parameters' => [[
                        'name' => 'id',
                        'in' => 'path',
                        'required' => true,
                        'schema' => ['type' => 'integer'],
                    ]],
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
                'get' => [
                    'operationId' => 'users.show',
                    'parameters' => [[
                        'name' => 'id',
                        'in' => 'path',
                        'required' => true,
                        'schema' => ['type' => 'integer'],
                    ]],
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
