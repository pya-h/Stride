<?php

declare(strict_types=1);

namespace Stride\Tests\Integration;

use Stride\Compiler\OpenApiEmitter;

use function Stride\Tests\assertSame;
use function Stride\Tests\assertTrue;
use function Stride\Tests\buildProject;
use function Stride\Tests\repositoryRoot;
use function Stride\Tests\runCommand;
use function Stride\Tests\test;

/** @return array{0: string, 1: \Stride\Compiler\CompilationResult} */
function openApiProject(): array
{
    static $built = null;
    if ($built !== null) {
        return $built;
    }

    return $built = buildProject('openapi', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(controllers: [C::class])]
final class AppModule
{
}
PHP,
        'app/Conflict.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

final class Conflict extends \RuntimeException
{
}
PHP,
        'app/Status.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

enum Status: string
{
    case Active = 'active';
    case Draft = 'draft';
}
PHP,
        'app/CreateItemDto.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Validation\Attributes\Email;
use Stride\Validation\Attributes\Max;
use Stride\Validation\Attributes\MaxLength;
use Stride\Validation\Attributes\Min;
use Stride\Validation\Attributes\MinLength;
use Stride\Validation\Attributes\Nullable;

final readonly class CreateItemDto
{
    public function __construct(
        #[MinLength(2), MaxLength(10)]
        public string $name,
        #[Email]
        public string $email,
        #[Min(1), Max(5)]
        public int $quantity = 1,
        public Status $status = Status::Active,
        #[Nullable]
        public ?string $note = null,
    ) {}
}
PHP,
        'app/ItemDto.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

final readonly class ItemDto
{
    public function __construct(
        public int $id,
        public string $name,
    ) {}
}
PHP,
        'app/SearchDto.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

final readonly class SearchDto
{
    public function __construct(
        public string $q = '',
        public int $page = 1,
    ) {}
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Body;
use Stride\Attributes\Controller;
use Stride\Attributes\Delete;
use Stride\Attributes\Get;
use Stride\Attributes\Header;
use Stride\Attributes\Name;
use Stride\Attributes\Post;
use Stride\Attributes\Response;
use Stride\Attributes\Throws;

#[Controller('')]
final class C
{
    #[Get('/items/{id:int}')]
    #[Name('items.show')]
    #[Response(200, ItemDto::class)]
    public function show(int $id, string $q = '', #[Header('x-token')] string $token = ''): array
    {
        return ['id' => $id, 'name' => $q];
    }

    #[Get('/search')]
    public function search(SearchDto $query): array
    {
        return ['q' => $query->q, 'page' => $query->page];
    }

    #[Post('/items')]
    #[Response(201, ItemDto::class)]
    #[Throws(Conflict::class, 409, code: 'conflict', message: 'Taken')]
    public function create(#[Body] CreateItemDto $dto): array
    {
        return ['id' => 1, 'name' => $dto->name];
    }

    #[Get('/plain')]
    public function plain(): string
    {
        return 'hi';
    }

    #[Delete('/items/{id:int}')]
    #[Response(204)]
    public function remove(int $id): null
    {
        return null;
    }
}
PHP,
    ], ['name' => 'Items API', 'version' => '2.0.0']);
}

/** @return array<string, mixed> */
function openApiDocument(): array
{
    [, $result] = openApiProject();

    return (new OpenApiEmitter($result->graph, $result->graph->config))->emit();
}

test('openapi emits paths, parameters and contracts from the graph', function (): void {
    $document = openApiDocument();

    assertSame('3.1.0', $document['openapi']);
    assertSame(['title' => 'Items API', 'version' => '2.0.0'], $document['info']);
    assertSame(['/items', '/items/{id}', '/plain', '/search'], array_keys($document['paths']));

    $show = $document['paths']['/items/{id}']['get'];
    assertSame('items.show', $show['operationId']);
    assertSame(
        ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
        $show['parameters'][0],
    );
    assertSame('query', $show['parameters'][1]['in']);
    assertSame('', $show['parameters'][1]['schema']['default']);
    assertSame('x-token', $show['parameters'][2]['name']);
    assertSame('header', $show['parameters'][2]['in']);
    assertSame(
        ['#/components/schemas/ItemDto'],
        [$show['responses']['200']['content']['application/json']['schema']['$ref']],
    );

    $search = $document['paths']['/search']['get'];
    assertSame(['q', 'page'], array_column($search['parameters'], 'name'));
    assertSame(['type' => 'integer', 'default' => 1], $search['parameters'][1]['schema']);

    assertSame(
        ['type' => 'string'],
        $document['paths']['/plain']['get']['responses']['200']['content']['text/plain']['schema'],
    );
    assertSame('No Content', $document['paths']['/items/{id}']['delete']['responses']['204']['description']);
});

test('openapi emits dto schemas with rules, enums and defaults', function (): void {
    $schemas = openApiDocument()['components']['schemas'];

    assertSame(['type' => 'string', 'minLength' => 2, 'maxLength' => 10], $schemas['CreateItemDto']['properties']['name']);
    assertSame(['type' => 'string', 'format' => 'email'], $schemas['CreateItemDto']['properties']['email']);
    assertSame(
        ['type' => 'integer', 'minimum' => 1, 'maximum' => 5, 'default' => 1],
        $schemas['CreateItemDto']['properties']['quantity'],
    );
    assertSame(
        ['type' => 'string', 'enum' => ['active', 'draft'], 'default' => 'active'],
        $schemas['CreateItemDto']['properties']['status'],
    );
    assertSame(
        ['type' => ['string', 'null'], 'default' => null],
        $schemas['CreateItemDto']['properties']['note'],
    );
    assertSame(['name', 'email'], $schemas['CreateItemDto']['required']);
    assertSame(['id', 'name'], $schemas['ItemDto']['required']);

    $create = openApiDocument()['paths']['/items']['post'];
    assertTrue($create['requestBody']['required']);
    assertSame(
        '#/components/schemas/CreateItemDto',
        $create['requestBody']['content']['application/json']['schema']['$ref'],
    );
    assertSame([201, 409], array_keys($create['responses']));
    assertSame('Taken', $create['responses']['409']['description']);
    assertSame(
        '#/components/schemas/Error',
        $create['responses']['409']['content']['application/json']['schema']['$ref'],
    );
    assertTrue(isset($schemas['Error']['properties']['error']['properties']['code']));
});

test('stride openapi is deterministic on stdout and with --output', function (): void {
    [$root] = openApiProject();
    $command = [PHP_BINARY, repositoryRoot() . '/bin/stride', 'openapi', '--root', $root];

    $first = runCommand($command);
    assertSame(0, $first['code'], $first['stderr']);
    $second = runCommand($command);
    assertSame($first['stdout'], $second['stdout'], 'openapi output must not vary between runs');
    assertTrue(str_ends_with($first['stdout'], "\n"));

    $decoded = json_decode($first['stdout'], true, 512, JSON_THROW_ON_ERROR);
    assertSame('3.1.0', $decoded['openapi']);

    $file = $root . '/openapi.json';
    $written = runCommand([...$command, '--output', $file]);
    assertSame(0, $written['code'], $written['stderr']);
    assertSame($first['stdout'], file_get_contents($file));
});
