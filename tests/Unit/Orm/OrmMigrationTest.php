<?php

declare(strict_types=1);

use Stride\Cli\Console;
use Stride\Db\PdoDatabase;
use Stride\Orm\Attributes\Column;
use Stride\Orm\Attributes\Entity;
use Stride\Orm\Attributes\Id;
use Stride\Orm\MetadataFactory;
use Stride\Orm\Schema\SchemaDiff;

use function Stride\Tests\assertSame;
use function Stride\Tests\assertTrue;
use function Stride\Tests\tempDirectory;
use function Stride\Tests\test;
use function Stride\Tests\writeFiles;

if (!extension_loaded('pdo_sqlite')) {
    return;
}

#[Entity(table: 'widgets')]
final class MigReviewWidget
{
    #[Id]
    public ?int $id = null;

    #[Column(length: 80)]
    public string $name = '';

    #[Column]
    public int $qty = 0;
}

/** @return string temp app root with a file-backed sqlite database */
function ormMigrationProject(): string
{
    $root = tempDirectory('orm-migration');
    writeFiles($root, [
        'config/app.php' => <<<'PHP'
<?php
return [
    'name' => 'orm-migration',
    'database' => [
        'default' => 'app',
        'connections' => ['app' => ['dsn' => 'sqlite:' . __DIR__ . '/../var/app.sqlite']],
        'migrations' => 'database/migrations',
    ],
    'orm' => [
        'entities' => [\MigReviewWidget::class],
    ],
    'cli' => [
        'providers' => [
            \Stride\Db\Cli\DbCommandProvider::class,
            \Stride\Orm\Cli\OrmCommandProvider::class,
        ],
    ],
];
PHP,
        'var/.gitkeep' => '',
    ]);

    return $root;
}

test('orm: generate-migration creates a runnable php migration from entity diff', function (): void {
    $root = ormMigrationProject();

    ob_start();
    $code = Console::main(['stride', 'orm:generate-migration', 'create_widgets', '--root', $root]);
    $out = (string) ob_get_clean();
    assertSame(0, $code, $out);
    assertTrue(str_contains($out, 'create table widgets'));

    $files = glob($root . '/database/migrations/*.php') ?: [];
    assertSame(1, count($files));
    $contents = (string) file_get_contents($files[0]);
    assertTrue(str_contains($contents, "createTable('widgets'"));
    assertTrue(str_contains($contents, "dropTable('widgets')"));
    assertTrue(str_contains($contents, "\$table->string('name', 80)"));

    ob_start();
    $code = Console::main(['stride', 'db:migrate', '--root', $root]);
    $out = (string) ob_get_clean();
    assertSame(0, $code, $out);
    assertTrue(str_contains($out, 'migrated:'));

    $db = PdoDatabase::fromDsn('sqlite:' . $root . '/var/app.sqlite');
    $db->execute("INSERT INTO widgets (name, qty) VALUES ('gear', 3)");
    assertSame('gear', $db->fetchOne('SELECT name FROM widgets')['name'] ?? null);

    // No further diff once the schema matches the entity.
    ob_start();
    $code = Console::main(['stride', 'orm:generate-migration', 'again', '--root', $root]);
    $out = (string) ob_get_clean();
    assertSame(0, $code, $out);
    assertTrue(str_contains($out, 'no schema changes detected'));
});

test('orm: generate-migration emits add-column operations for missing columns', function (): void {
    $root = ormMigrationProject();
    $db = PdoDatabase::fromDsn('sqlite:' . $root . '/var/app.sqlite');
    $db->execute('CREATE TABLE widgets (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(80) NOT NULL)');

    ob_start();
    $code = Console::main(['stride', 'orm:generate-migration', 'add_qty', '--root', $root]);
    $out = (string) ob_get_clean();
    assertSame(0, $code, $out);
    assertTrue(str_contains($out, 'add column widgets.qty'));

    $files = glob($root . '/database/migrations/*.php') ?: [];
    assertSame(1, count($files));
    $contents = (string) file_get_contents($files[0]);
    assertTrue(str_contains($contents, "\$schema->addColumn('widgets', 'qty', 'integer'"));
    assertTrue(str_contains($contents, "\$schema->dropColumn('widgets', 'qty')"));

    ob_start();
    $code = Console::main(['stride', 'db:migrate', '--root', $root]);
    $out = (string) ob_get_clean();
    assertSame(0, $code, $out);

    $db->execute("INSERT INTO widgets (name, qty) VALUES ('gear', 5)");
    assertSame(5, $db->fetchOne('SELECT qty FROM widgets')['qty'] ?? null);
});

test('orm: schema diff reports creates, warnings and unsupported type changes', function (): void {
    $widget = MetadataFactory::fromClass(MigReviewWidget::class);
    $metadata = [MigReviewWidget::class => $widget];

    $empty = SchemaDiff::diff($metadata, [], 'sqlite');
    assertSame(1, count($empty['operations']));
    assertSame('createTable', $empty['operations'][0]['op'] ?? null);

    $matching = SchemaDiff::diff($metadata, ['widgets' => ['id' => 'INTEGER', 'name' => 'TEXT', 'qty' => 'INTEGER']], 'sqlite');
    assertSame([], $matching['operations']);
    assertSame([], $matching['unsupported']);

    $extra = SchemaDiff::diff($metadata, [
        'widgets' => ['id' => 'INTEGER', 'name' => 'TEXT', 'qty' => 'INTEGER', 'legacy' => 'TEXT'],
        'audit_log' => ['id' => 'INTEGER'],
        'stride_migrations' => ['id' => 'INTEGER'],
    ], 'sqlite');
    assertSame(2, count($extra['warnings'])); // legacy column + audit_log; ledger ignored

    $mismatch = SchemaDiff::diff($metadata, ['widgets' => ['id' => 'int', 'name' => 'varchar(80)', 'qty' => 'varchar(10)']], 'mysql');
    assertTrue($mismatch['unsupported'] !== []);
    assertTrue(str_contains($mismatch['unsupported'][0] ?? '', 'widgets.qty'));
});
