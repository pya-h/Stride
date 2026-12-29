<?php

declare(strict_types=1);

use Stride\ContractFirst\ContractDocumentLoader;
use Stride\ContractFirst\ContractFirstCommandProvider;
use Stride\ContractFirst\ContractGenerator;

use function Stride\Tests\assertContains;
use function Stride\Tests\assertSame;
use function Stride\Tests\tempDirectory;
use function Stride\Tests\test;

test('contract-first: loader accepts JSON and the YAML subset', function (): void {
    $root = tempDirectory('contract-first-loader');
    $json = $root . '/contract.json';
    file_put_contents($json, '{"openapi":"3.1.0","paths":{"/users":{"get":{"responses":{"200":{"description":"ok"}}}}}}');
    $document = (new ContractDocumentLoader())->load($json);
    assertSame('3.1.0', $document['openapi']);

    $yaml = $root . '/contract.yaml';
    file_put_contents($yaml, "---\nopenapi: 3.1.0 # contract version\npaths:\n  /users:\n    get:\n      responses:\n        '200':\n          description: ok\n...\n");
    $document = (new ContractDocumentLoader())->load($yaml);
    assertSame('3.1.0', $document['openapi']);
    assertSame('ok', $document['paths']['/users']['get']['responses']['200']['description']);
});

test('contract-first: generator emits DTO and controller scaffolds', function (): void {
    $document = [
        'openapi' => '3.1.0',
        'paths' => ['/users/{id}' => ['get' => ['operationId' => 'showUser', 'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]], 'responses' => ['200' => ['description' => 'ok']]]]],
        'components' => ['schemas' => ['User' => [
            'type' => 'object',
            'required' => ['id'],
            'properties' => ['id' => ['type' => 'integer']],
        ]]],
    ];
    $files = (new ContractGenerator())->generate($document, 'App\\Contract');
    assertContains('final class User', $files['Dtos/User.php']);
    assertContains("#[Get('/users/{id:int}')]", $files['ContractController.php']);
    assertContains('public function showUser(', $files['ContractController.php']);
    assertContains('int $id,', $files['ContractController.php']);
    assertContains('final class ContractModule', $files['ContractModule.php']);
});

test('contract-first: generator keeps DTO constructor parameters valid and binds request locations', function (): void {
    $document = [
        'openapi' => '3.1.0',
        'paths' => ['/users/{id}' => [
            'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
            'get' => [
                'operationId' => 'showUser',
                'parameters' => [['name' => 'verbose', 'in' => 'query', 'schema' => ['type' => 'boolean']]],
                'requestBody' => ['content' => ['application/json' => ['schema' => ['type' => 'object']]]],
                'responses' => ['200' => ['description' => 'ok']],
            ],
        ]],
        'components' => ['schemas' => ['User' => [
            'type' => 'object',
            'properties' => [
                'nickname' => ['type' => 'string'],
                'id' => ['type' => 'integer'],
            ],
            'required' => ['id'],
        ]]],
    ];
    $files = (new ContractGenerator())->generate($document, 'App\\Contract');
    $dto = $files['Dtos/User.php'];
    assertContains('public int $id,', $dto);
    assertContains('?string $nickname = null', $dto);

    $dtoPath = tempnam(sys_get_temp_dir(), 'stride-contract-');
    file_put_contents($dtoPath, $dto);
    exec('php -l ' . escapeshellarg($dtoPath) . ' 2>&1', $output, $status);
    unlink($dtoPath);
    assertSame(0, $status);

    $controller = $files['ContractController.php'];
    assertContains('#[Query(\'verbose\')]', $controller);
    assertContains('Request $request', $controller);
    assertContains('string $id', $controller);
});

test('contract-first: generator avoids path and body parameter name collisions', function (): void {
    $document = [
        'openapi' => '3.1.0',
        'paths' => ['/things/{body}' => [
            'post' => [
                'operationId' => 'updateThing',
                'parameters' => [[
                    'name' => 'body',
                    'in' => 'path',
                    'required' => true,
                    'schema' => ['type' => 'string'],
                ]],
                'requestBody' => [
                    'required' => true,
                    'content' => ['application/json' => ['schema' => ['type' => 'object']]],
                ],
                'responses' => ['204' => ['description' => 'ok']],
            ],
        ]],
    ];

    $controller = (new ContractGenerator())->generate($document, 'App\\Contract')['ContractController.php'];
    assertContains('string $body2', $controller);
    assertContains('Request $request', $controller);
    assertContains("#[Post('/things/{body2}')]", $controller);
});

test('contract-first: verifier reports parameter and response drift', function (): void {
    $contract = [
        'openapi' => '3.1.0',
        'paths' => [
            '/users/{id}' => ['get' => [
                'parameters' => [[
                    'name' => 'id',
                    'in' => 'path',
                    'required' => true,
                    'schema' => ['type' => 'integer'],
                ]],
                'responses' => ['200' => [
                    'description' => 'ok',
                    'content' => ['application/json' => ['schema' => ['type' => 'object']]],
                ]],
            ]],
        ],
    ];
    $implementation = [
        'openapi' => '3.1.0',
        'paths' => [
            '/users/{id}' => ['get' => [
                'parameters' => [[
                    'name' => 'id',
                    'in' => 'path',
                    'required' => true,
                    'schema' => ['type' => 'string'],
                ]],
                'responses' => ['200' => [
                    'description' => 'ok',
                    'content' => ['application/json' => ['schema' => ['type' => 'object']]],
                ]],
            ]],
        ],
    ];

    $provider = new ContractFirstCommandProvider();
    $method = new ReflectionMethod($provider, 'contractDrift');
    $drift = $method->invoke($provider, $contract, $implementation['paths'], $implementation);

    assertContains('parameter id:path differs', implode("\n", $drift));
});

test('contract-first: verifier includes path-level parameters', function (): void {
    $contract = [
        'openapi' => '3.1.0',
        'paths' => ['/users/{id}' => [
            'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
            'get' => ['responses' => ['200' => ['description' => 'ok']]],
        ]],
    ];
    $implementation = [
        'openapi' => '3.1.0',
        'paths' => ['/users/{id}' => [
            'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
            'get' => ['responses' => ['200' => ['description' => 'ok']]],
        ]],
    ];

    $provider = new ContractFirstCommandProvider();
    $method = new ReflectionMethod($provider, 'contractDrift');
    $drift = $method->invoke($provider, $contract, $implementation['paths'], $implementation);

    assertContains('parameter id:path differs', implode("\n", $drift));
});
