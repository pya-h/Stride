<?php

declare(strict_types=1);

use Stride\ContractFirst\ContractDocumentLoader;
use Stride\ContractFirst\ContractFirstCommandProvider;
use Stride\ContractFirst\ContractGenerator;

use function Stride\Tests\assertContains;
use function Stride\Tests\assertMatches;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\assertTrue;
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

test('contract-first: generated DTO fromArray tolerates omitted optional fields', function (): void {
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

    $files = (new ContractGenerator())->generate($document, 'Stride\\Tests\\Fixture\\ContractOptional');
    assertContains("(\$data['email'] ?? null)", $files['Dtos/User.php']);

    $root = tempDirectory('contract-optional');
    $path = $root . '/User.php';
    file_put_contents($path, $files['Dtos/User.php']);
    require_once $path;
    $class = 'Stride\\Tests\\Fixture\\ContractOptional\\User';

    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        throw new \ErrorException($message, 0, $severity, $file, $line);
    });
    try {
        $user = $class::fromArray(['id' => 7]);
        assertSame(7, $user->id);
        assertSame(null, $user->email);
    } finally {
        restore_error_handler();
    }
});

test('contract-first: generated scaffolds avoid reserved and imported class name collisions', function (): void {
    $document = [
        'openapi' => '3.1.0',
        'paths' => [
            '/requests' => ['get' => [
                'operationId' => 'getRequest',
                'responses' => ['200' => [
                    'description' => 'ok',
                    'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Request']]],
                ]],
            ]],
        ],
        'components' => ['schemas' => [
            'Request' => [
                'type' => 'object',
                'required' => ['id'],
                'properties' => ['id' => ['type' => 'integer']],
            ],
            'ContractController' => [
                'type' => 'object',
                'required' => ['id'],
                'properties' => ['id' => ['type' => 'integer']],
            ],
            'Get' => [
                'type' => 'object',
                'required' => ['id'],
                'properties' => ['id' => ['type' => 'integer']],
            ],
        ]],
    ];

    $namespace = 'Stride\\Tests\\Fixture\\ContractReserved';
    $files = (new ContractGenerator())->generate($document, $namespace);
    assertContains('final class Request2', $files['Dtos/Request2.php']);
    assertContains('final class ContractController2', $files['Dtos/ContractController2.php']);
    assertContains('final class Get2', $files['Dtos/Get2.php']);
    assertContains('): Request2', $files['ContractController.php']);

    $root = tempDirectory('contract-reserved');
    foreach ($files as $relative => $source) {
        if (!str_ends_with($relative, '.php')) {
            continue;
        }
        $path = $root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $source);
        exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($path) . ' 2>&1', $output, $status);
        assertSame(0, $status, implode("\n", $output));
        $output = [];
    }
    require_once $root . '/Dtos/Request2.php';
    require_once $root . '/ContractController.php';
    assertTrue(class_exists($namespace . '\\Request2', false));
});

test('contract-first: verifier matches JSON media types with parameters and vendor suffixes', function (): void {
    $contract = [
        'openapi' => '3.1.0',
        'paths' => ['/things' => ['post' => [
            'requestBody' => ['content' => [
                'Application/Json; charset=UTF-8' => ['schema' => ['type' => 'object']],
            ]],
            'responses' => ['200' => [
                'description' => 'ok',
                'content' => [
                    'application/vnd.api+json; charset=utf-8' => ['schema' => ['type' => 'object']],
                ],
            ]],
        ]]],
    ];
    $implementation = [
        'openapi' => '3.1.0',
        'paths' => ['/things' => ['post' => [
            'requestBody' => ['content' => [
                'application/json' => ['schema' => ['type' => 'object']],
            ]],
            'responses' => ['200' => [
                'description' => 'ok',
                'content' => ['application/json' => ['schema' => ['type' => 'object']]],
            ]],
        ]]],
    ];

    $provider = new ContractFirstCommandProvider();
    $method = new ReflectionMethod($provider, 'contractDrift');
    $drift = $method->invoke($provider, $contract, $implementation['paths'], $implementation);
    assertSame([], $drift);
});

test('contract-first: verifier compares request-body requiredness and JSON media support', function (): void {
    $schema = ['type' => 'object'];
    $contract = [
        'openapi' => '3.1.0',
        'paths' => ['/things' => ['post' => [
            'requestBody' => [
                'required' => true,
                'content' => ['application/json' => ['schema' => $schema]],
            ],
        ]]],
    ];
    $implementation = [
        'openapi' => '3.1.0',
        'paths' => ['/things' => ['post' => [
            'requestBody' => [
                'required' => false,
                'content' => ['application/json' => ['schema' => $schema]],
            ],
        ]]],
    ];

    $provider = new ContractFirstCommandProvider();
    $method = new ReflectionMethod($provider, 'contractDrift');
    $drift = $method->invoke($provider, $contract, $implementation['paths'], $implementation);
    assertContains('request body requiredness differs', implode("\n", $drift));

    $implementation['paths']['/things']['post']['requestBody']['content'] = [
        'application/xml' => ['schema' => $schema],
    ];
    $drift = $method->invoke($provider, $contract, $implementation['paths'], $implementation);
    assertContains('request body media type differs', implode("\n", $drift));
});

test('contract-first: wildcard 2XX responses round-trip with concrete generated responses', function (): void {
    $user = [
        'type' => 'object',
        'required' => ['id'],
        'properties' => ['id' => ['type' => 'integer']],
    ];
    $responses = ['2XX' => [
        'description' => 'ok',
        'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/User']]],
    ]];
    $document = [
        'openapi' => '3.1.0',
        'paths' => ['/users' => ['get' => ['operationId' => 'listUsers', 'responses' => $responses]]],
        'components' => ['schemas' => ['User' => $user]],
    ];
    $controller = (new ContractGenerator())->generate($document, 'App\\Contract')['ContractController.php'];
    assertContains('#[Returns(200)]', $controller);

    $implementation = [
        'openapi' => '3.1.0',
        'paths' => ['/users' => ['get' => [
            'responses' => ['200' => [
                'description' => 'OK',
                'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/User']]],
            ]],
        ]]],
        'components' => ['schemas' => ['User' => $user]],
    ];
    $provider = new ContractFirstCommandProvider();
    $method = new ReflectionMethod($provider, 'contractDrift');
    $drift = $method->invoke($provider, $document, $implementation['paths'], $implementation);
    assertSame([], $drift);

    $implementation['paths']['/users']['get']['responses']['200']['content']['application/json']['schema'] = ['type' => 'object'];
    $drift = $method->invoke($provider, $document, $implementation['paths'], $implementation);
    assertContains('2XX (200) schema differs', implode("\n", $drift));
});

test('contract-first: bodyless response statuses generate void handlers and ignore response content', function (): void {
    $document = [
        'openapi' => '3.1.0',
        'paths' => [
            '/gone' => ['delete' => ['operationId' => 'gone', 'responses' => ['204' => [
                'description' => 'gone',
                'content' => ['application/json' => ['schema' => ['type' => 'object']]],
            ]]]],
            '/reset' => ['post' => ['operationId' => 'reset', 'responses' => ['205' => [
                'description' => 'reset',
                'content' => ['application/json' => ['schema' => ['type' => 'string']]],
            ]]]],
        ],
    ];
    $controller = (new ContractGenerator())->generate($document, 'App\\Contract')['ContractController.php'];
    assertMatches('/public function gone\\(\\): void/', $controller);
    assertMatches('/public function reset\\(\\): void/', $controller);

    $implementation = [
        'openapi' => '3.1.0',
        'paths' => ['/gone' => ['delete' => ['responses' => ['204' => ['description' => 'No Content']]]]],
    ];
    $contract = [
        'openapi' => '3.1.0',
        'paths' => ['/gone' => ['delete' => ['responses' => ['204' => [
            'description' => 'gone',
            'content' => ['application/json' => ['schema' => ['type' => 'object']]],
        ]]]]],
    ];
    $provider = new ContractFirstCommandProvider();
    $method = new ReflectionMethod($provider, 'contractDrift');
    assertSame([], $method->invoke($provider, $contract, $implementation['paths'], $implementation));
});

test('contract-first: generator rejects operations with multiple successful responses', function (): void {
    $document = [
        'openapi' => '3.1.0',
        'paths' => ['/users' => ['get' => [
            'responses' => [
                '204' => ['description' => 'no content'],
                '200' => ['description' => 'users', 'content' => ['application/json' => ['schema' => ['type' => 'object']]]],
            ],
        ]]],
    ];

    $error = assertThrows(\InvalidArgumentException::class, static function () use ($document): void {
        (new ContractGenerator())->generate($document, 'App\\Contract');
    });
    assertContains('multiple successful responses', $error->getMessage());
});

test('contract-first: YAML subset parses nested sequence mappings, escapes, scientific floats and URLs', function (): void {
    $dir = tempDirectory('contract-first-yaml-fixes');
    $yaml = $dir . '/api.yaml';
    file_put_contents($yaml, implode("\n", [
        'openapi: 3.1.0',
        'info:',
        '  title: "Quoted \\"Title\\""',
        '  url: https://example.test:8443/api',
        '  eps: 1.0e-5',
        '  tags: ["a,b", c]',
        '  items:',
        '    - schema:',
        '        type: string',
        '      name: id',
        '    -',
        '      nested: ok',
        '  bare_quote: "\'"',
        '',
    ]));
    $doc = (new ContractDocumentLoader())->load($yaml);
    assertSame('Quoted "Title"', $doc['info']['title']);
    assertSame('https://example.test:8443/api', $doc['info']['url']);
    assertSame(1e-5, $doc['info']['eps']);
    assertSame(['a,b', 'c'], $doc['info']['tags']);
    assertSame(['schema' => ['type' => 'string'], 'name' => 'id'], $doc['info']['items'][0]);
    assertSame(['nested' => 'ok'], $doc['info']['items'][1]);
});

test('contract-first: generator handles underscore names, nullable ref body and number/bool path params', function (): void {
    $document = [
        'openapi' => '3.1.0',
        'paths' => [
            '/items/{ratio}/{flag}' => [
                'post' => [
                    'operationId' => 'updateItem',
                    'parameters' => [
                        ['name' => 'ratio', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'number']],
                        ['name' => 'flag', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'boolean']],
                    ],
                    'requestBody' => [
                        'required' => true,
                        'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/NullPayload']]],
                    ],
                    'responses' => ['204' => ['description' => 'ok']],
                ],
            ],
        ],
        'components' => ['schemas' => [
            '___123' => [
                'type' => 'object',
                'properties' => ['x' => ['type' => 'integer']],
            ],
            'NullPayload' => [
                'type' => ['object', 'null'],
                'properties' => ['name' => ['type' => 'string']],
            ],
        ]],
    ];

    $files = (new ContractGenerator())->generate($document, 'App\\CfReg');
    assertTrue(isset($files['Dtos/Schema123.php']), 'underscore-only prefix before digits must produce valid class name');
    $controller = $files['ContractController.php'];
    assertContains('string $ratio,', $controller);
    assertContains('string $flag,', $controller);
    assertContains('        #[Body] ?NullPayload $body = null,', $controller);
});

test('contract-first: canonical schema preserves distinct typed enums and normalizes OAS 3.0 nullable', function (): void {
    $provider = new ContractFirstCommandProvider();
    $canonical = new ReflectionMethod($provider, 'canonicalSchema');

    $a = $canonical->invoke($provider, ['enum' => [false, null, '', 1, '1', true]], []);
    assertSame(6, count($a['enum']));

    $oas30 = $canonical->invoke($provider, ['type' => 'string', 'nullable' => true], []);
    $oas31 = $canonical->invoke($provider, ['type' => ['string', 'null']], []);
    assertSame($oas31, $oas30);
});
