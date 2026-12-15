<?php

declare(strict_types=1);

use Stride\Cli\Console;
use Stride\Compiler\Compiler;
use Stride\Db\PdoDatabase;
use Stride\Db\Schema\SchemaBuilder;
use Stride\Db\Schema\TableDefinition;
use Stride\Orm\Codegen\ClientGenerator;

use function Stride\Tests\assertContains;
use function Stride\Tests\assertNotContains;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertTrue;
use function Stride\Tests\diagnosticText;
use function Stride\Tests\project;
use function Stride\Tests\test;

/** @return array{0: string, 1: string} root, client class name */
function ormGeneratorProject(): array
{
    $root = project('orm-generator', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(controllers: [HelloController::class])]
final class AppModule {}
PHP,
        'app/HelloController.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('/hello')]
final class HelloController
{
    #[Get('')]
    public function hello(): array
    {
        return ['ok' => true];
    }
}
PHP,
        'app/Author.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Orm\Attributes\Column;
use Stride\Orm\Attributes\Entity;
use Stride\Orm\Attributes\Id;
use Stride\Orm\Attributes\OneToMany;

#[Entity]
final class Author
{
    #[Id]
    public ?int $id = null;

    #[Column(length: 100)]
    public string $name = '';

    /** @var list<Book> */
    #[OneToMany(target: Book::class, mappedBy: 'author')]
    public array $books = [];
}
PHP,
        'app/Book.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Orm\Attributes\Column;
use Stride\Orm\Attributes\Entity;
use Stride\Orm\Attributes\Id;
use Stride\Orm\Attributes\ManyToOne;

#[Entity]
final class Book
{
    #[Id]
    public ?int $id = null;

    #[Column(length: 200)]
    public string $title = '';

    #[ManyToOne(target: Author::class, nullable: true)]
    public ?Author $author = null;
}
PHP,
    ], [
        'generators' => [ClientGenerator::class],
        'orm' => [
            'entities' => ['{{NS}}\\Author', '{{NS}}\\Book'],
            'client_class' => '{{NS}}\\Orm\\Client',
        ],
    ]);

    $config = require $root . '/config/app.php';
    $namespace = (string) $config['namespace'];

    return [$root, rtrim($namespace, '\\') . '\\Orm\\Client'];
}

test('orm: generator emits a typed client with embedded metadata', function (): void {
    [$root, $clientClass] = ormGeneratorProject();
    $config = require $root . '/config/app.php';

    $result = (new Compiler($root, $config))->compile();
    assertTrue($result->ok(), diagnosticText($result));

    $source = $result->extraArtifacts['app/Orm/Client.php'] ?? null;
    assertTrue(is_string($source));
    assertTrue(str_contains((string) $source, 'final class Client extends \\Stride\\Orm\\Orm'));
    assertTrue(str_contains((string) $source, 'public function authors(): \\Stride\\Orm\\Repository'));
    assertTrue(str_contains((string) $source, 'public \\Stride\\Orm\\Repository $authors;'));
    assertTrue(str_contains((string) $source, 'public function books(): \\Stride\\Orm\\Repository'));
    assertTrue(str_contains((string) $source, "'table' => 'authors'"));
    assertGeneratedWithoutReflection($source);

    // Deterministic: recompiling yields byte-identical output.
    $again = (new Compiler($root, $config))->compile();
    assertSame($source, $again->extraArtifacts['app/Orm/Client.php'] ?? null);

    // The generated client actually works at runtime (no reflection needed:
    // metadata is embedded, repositories come from the generated class).
    $file = $root . '/app/Orm/Client.php';
    $dir = dirname($file);
    if (!is_dir($dir)) {
        mkdir($dir, 0777, true);
    }
    file_put_contents($file, (string) $source);
    require_once $file;
    assertTrue(class_exists($clientClass));

    $db = PdoDatabase::fromDsn('sqlite::memory:');
    $schema = SchemaBuilder::forDatabase($db);
    $schema->createTable('authors', static function (TableDefinition $table): void {
        $table->id();
        $table->string('name', 100);
    });
    $schema->createTable('books', static function (TableDefinition $table): void {
        $table->id();
        $table->string('title', 200);
        $table->foreignId('author_id', 'authors')->nullable();
    });

    $client = new $clientClass($db);
    if (!$client instanceof \Stride\Orm\Orm) {
        throw new RuntimeException('generated client must extend Orm');
    }
    $entityNamespace = str_replace('\\Orm\\Client', '', $clientClass);
    $author = $client->repositoryForName($entityNamespace . '\\Author')->create(['name' => 'Ada']);
    assertSame(1, get_object_vars($author)['id'] ?? null);
    $book = $client->repositoryForName($entityNamespace . '\\Book')->create(['title' => 'Notes']);
    assertSame(1, get_object_vars($book)['id'] ?? null);
    $foundAuthor = $client->repositoryForName($entityNamespace . '\\Author')->find(1);
    assertSame('Ada', $foundAuthor !== null ? (get_object_vars($foundAuthor)['name'] ?? null) : null);
    // Typed properties exist on the generated class (phpstan-friendly access).
    if (!class_exists($clientClass)) {
        throw new RuntimeException('generated client class missing');
    }
    assertTrue((new ReflectionClass($clientClass))->hasProperty('authors'));
});

function assertGeneratedWithoutReflection(?string $source): void
{
    // Generated runtime code must not need reflection classes.
    assertTrue(is_string($source) && !str_contains($source, 'Reflection'), 'generated client must not reference Reflection');
}

test('orm: stride build writes the generated client and check passes', function (): void {
    [$root] = ormGeneratorProject();

    ob_start();
    $code = Console::main(['stride', 'build', '--root', $root]);
    $out = (string) ob_get_clean();
    assertSame(0, $code, $out);
    assertTrue(is_file($root . '/app/Orm/Client.php'));
    assertTrue(str_contains($out, 'app/Orm/Client.php'));

    ob_start();
    $code = Console::main(['stride', 'build', '--root', $root, '--check']);
    $out = (string) ob_get_clean();
    assertSame(0, $code, $out);
});

test('orm: generator skips accessors that collide with Orm public methods', function (): void {
    $root = project('orm-reserved-accessor', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(controllers: [HelloController::class])]
final class AppModule {}
PHP,
        'app/HelloController.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('/hello')]
final class HelloController
{
    #[Get('')]
    public function hello(): array
    {
        return ['ok' => true];
    }
}
PHP,
        'app/Ledger.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Orm\Attributes\Column;
use Stride\Orm\Attributes\Entity;
use Stride\Orm\Attributes\Id;

#[Entity(table: 'transaction')]
final class Ledger
{
    #[Id]
    public ?int $id = null;

    #[Column]
    public string $label = '';
}
PHP,
    ], [
        'generators' => [ClientGenerator::class],
        'orm' => [
            'entities' => ['{{NS}}\\Ledger'],
            'client_class' => '{{NS}}\\Orm\\Client',
        ],
    ]);

    $config = require $root . '/config/app.php';
    $result = (new Compiler($root, $config))->compile();
    assertTrue($result->ok(), diagnosticText($result));
    $source = $result->extraArtifacts['app/Orm/Client.php'] ?? null;
    assertTrue(is_string($source));
    assertNotContains('public function transaction()', (string) $source);
    assertNotContains('public \Stride\Orm\Repository $transaction;', (string) $source);
    assertContains('public function ledger():', (string) $source);

    // The reserved table stays reachable through Orm::__get().
    $file = $root . '/app/Orm/Client.php';
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0777, true);
    }
    file_put_contents($file, (string) $source);
    require_once $file;
    $clientClass = rtrim((string) $config['namespace'], '\\') . '\\Orm\\Client';
    $db = PdoDatabase::fromDsn('sqlite::memory:');
    SchemaBuilder::forDatabase($db)->createTable('transaction', static function (TableDefinition $table): void {
        $table->id();
        $table->string('label');
    });
    $client = new $clientClass($db);
    if (!$client instanceof \Stride\Orm\Orm) {
        throw new RuntimeException('generated client must extend Orm');
    }
    $row = $client->__get('transaction')->create(['label' => 'ledger entry']);
    assertSame('ledger entry', get_object_vars($row)['label'] ?? null);
});
