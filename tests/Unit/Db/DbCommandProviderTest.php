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
