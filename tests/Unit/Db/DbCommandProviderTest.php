<?php

declare(strict_types=1);

use Stride\Cli\Console;

use function Stride\Tests\assertSame;
use function Stride\Tests\assertTrue;
use function Stride\Tests\tempDirectory;
use function Stride\Tests\test;
use function Stride\Tests\writeFiles;

if (!extension_loaded('pdo_sqlite')) {
    return;
}

test('db cli: provider runs migrate/status/rollback when configured', function (): void {
    $root = tempDirectory('db-cli');
    writeFiles($root, [
        'config/app.php' => <<<'PHP'
<?php
return [
    'name' => 'db-cli',
    'database' => [
        'default' => 'app',
        'connections' => ['app' => ['dsn' => 'sqlite:' . __DIR__ . '/../var/app.sqlite']],
        'migrations' => 'database/migrations',
    ],
    'cli' => [
        'providers' => [\Stride\Db\Cli\DbCommandProvider::class],
    ],
];
PHP,
        'database/migrations/20260101_000001_create_notes.sql' => "-- migrate:up\nCREATE TABLE notes (id INTEGER PRIMARY KEY AUTOINCREMENT, body TEXT NOT NULL);\n-- migrate:down\nDROP TABLE notes;\n",
        'var/.gitkeep' => '',
    ]);

    ob_start();
    $code = Console::main(['stride', 'db:status', '--root', $root]);
    $out = (string) ob_get_clean();
    assertSame(0, $code);
    assertTrue(str_contains($out, '[pending]'));
    assertTrue(str_contains($out, '20260101_000001_create_notes.sql'));

    ob_start();
    $code = Console::main(['stride', 'db:migrate', '--root', $root]);
    $out = (string) ob_get_clean();
    assertSame(0, $code);
    assertTrue(str_contains($out, 'migrated: 20260101_000001_create_notes.sql'));

    ob_start();
    $code = Console::main(['stride', 'db:status', '--root', $root]);
    $out = (string) ob_get_clean();
    assertSame(0, $code);
    assertTrue(str_contains($out, '[applied]'));

    ob_start();
    $code = Console::main(['stride', 'db:rollback', '--root', $root]);
    $out = (string) ob_get_clean();
    assertSame(0, $code);
    assertTrue(str_contains($out, 'rolled back: 20260101_000001_create_notes.sql'));
});

test('db cli: db:make creates a runnable php migration and db:make-sql a sql one', function (): void {
    $root = tempDirectory('db-make');
    writeFiles($root, [
        'config/app.php' => <<<'PHP'
<?php
return [
    'name' => 'db-make',
    'database' => [
        'default' => 'app',
        'connections' => ['app' => ['dsn' => 'sqlite:' . __DIR__ . '/../var/app.sqlite']],
        'migrations' => 'database/migrations',
    ],
    'cli' => [
        'providers' => [\Stride\Db\Cli\DbCommandProvider::class],
    ],
];
PHP,
        'var/.gitkeep' => '',
    ]);

    ob_start();
    $code = Console::main(['stride', 'db:make', 'create_notes', '--root', $root]);
    $out = (string) ob_get_clean();
    assertSame(0, $code, $out);
    assertTrue(str_contains($out, '.php'));
    $created = glob($root . '/database/migrations/*.php') ?: [];
    assertSame(1, count($created));
    $contents = (string) file_get_contents($created[0]);
    assertTrue(str_contains($contents, 'implements Migration'));
    assertTrue(str_contains($contents, 'function up(Database $db)'));
    assertTrue(str_contains($contents, 'function down(Database $db)'));

    ob_start();
    $code = Console::main(['stride', 'db:make-sql', 'create_tags', '--root', $root]);
    $out = (string) ob_get_clean();
    assertSame(0, $code, $out);
    assertSame(1, count(glob($root . '/database/migrations/*.sql') ?: []));

    // Give the SQL template real statements, then both must migrate cleanly.
    $sqlFiles = glob($root . '/database/migrations/*.sql') ?: [];
    file_put_contents($sqlFiles[0], "-- migrate:up\nCREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT);\n-- migrate:down\nDROP TABLE tags;\n");
    ob_start();
    $code = Console::main(['stride', 'db:migrate', '--root', $root]);
    $out = (string) ob_get_clean();
    assertSame(0, $code, $out);
    assertTrue(str_contains($out, 'migrated:'));
    assertTrue(str_contains($out, '.php'));
    assertTrue(str_contains($out, '.sql'));
});

test('db cli: schedule:install creates scheduler storage', function (): void {
    $root = tempDirectory('schedule-install');
    writeFiles($root, [
        'config/app.php' => <<<'PHP'
<?php
return [
    'database' => [
        'default' => 'app',
        'connections' => ['app' => ['dsn' => 'sqlite:' . __DIR__ . '/../var/app.sqlite']],
    ],
    'cli' => [
        'providers' => [\Stride\Db\Cli\DbCommandProvider::class],
    ],
];
PHP,
        'var/.gitkeep' => '',
    ]);

    ob_start();
    $code = Console::main(['stride', 'schedule:install', '--root', $root]);
    $out = (string) ob_get_clean();
    assertSame(0, $code, $out);
    assertTrue(str_contains($out, 'scheduler storage ready'));

    $pdo = new PDO('sqlite:' . $root . '/var/app.sqlite');
    $statement = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'stride_schedule_runs'");
    assertTrue($statement !== false && $statement->fetchColumn() === 'stride_schedule_runs');
});
