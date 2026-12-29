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
    file_put_contents($yaml, "openapi: 3.1.0\npaths:\n  /users:\n    get:\n      responses:\n        '200':\n          description: ok\n");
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
    assertContains('#[Get(\'/users/{id}\')]', $files['ContractController.php']);
    assertContains('public function showUser(int $id): array', $files['ContractController.php']);
    assertContains('final class ContractModule', $files['ContractModule.php']);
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
