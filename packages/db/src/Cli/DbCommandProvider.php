<?php

declare(strict_types=1);

namespace Stride\Db\Cli;

use Stride\Application;
use Stride\Cli\CommandProvider;
use Stride\Config\Config;
use Stride\Db\DatabaseConfig;
use Stride\Db\Migration\Migrator;
use Stride\Db\PdoDatabase;
use Stride\Db\PdoOutboxStore;
use Stride\Db\PdoScheduleStore;
use Stride\Events\Outbox\JsonEventSerializer;
use Stride\Events\Outbox\OutboxWorker;
use Throwable;

final class DbCommandProvider implements CommandProvider
{
    public function commands(): array
    {
        return [
            ['name' => 'db:migrate', 'description' => 'Run pending database migrations'],
            ['name' => 'db:rollback', 'description' => 'Rollback the last N migrations (argument: N, default 1)'],
            ['name' => 'db:status', 'description' => 'Show migration status'],
            ['name' => 'db:make', 'description' => 'Create a PHP migration (argument: name)'],
            ['name' => 'db:make-sql', 'description' => 'Create a SQL migration file (argument: name)'],
            ['name' => 'events:work', 'description' => 'Process one batch of database outbox events'],
            ['name' => 'schedule:install', 'description' => 'Create scheduler run-history and retry tables'],
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $options
     */
    public function handle(string $command, string $root, array $config, array $options): int
    {
        try {
            return match ($command) {
                'db:migrate' => $this->migrate($root, $config),
                'db:rollback' => $this->rollback($root, $config, $options),
                'db:status' => $this->status($root, $config),
                'db:make' => $this->make($root, $config, $options),
                'db:make-sql' => $this->makeSql($root, $config, $options),
                'events:work' => $this->workEvents($root, $config, $options),
                'schedule:install' => $this->installSchedules($config),
                default => 2,
            };
        } catch (Throwable $e) {
            fwrite(STDERR, 'error: ' . $e->getMessage() . "\n");
            return 1;
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $options
     */
    private function workEvents(string $root, array $config, array $options): int
    {
        $appModule = $config['app_module'] ?? null;
        if (!is_string($appModule) || $appModule === '') {
            fwrite(STDERR, "error: app_module is required for events:work\n");

            return 1;
        }

        $app = Application::create($appModule, $root);
        $events = $app->eventBus();
        if ($events === null) {
            fwrite(STDERR, "error: the application does not expose an event bus\n");

            return 1;
        }

        DatabaseConfig::fromConfig(new Config($config));
        $database = new PdoDatabase(new Config($config));
        $limit = (int) ($options['argument'] ?? 100);
        $worker = new OutboxWorker(
            new PdoOutboxStore($database),
            new JsonEventSerializer(),
            $events,
        );
        $processed = $worker->runOnce('cli-' . getmypid() . '-' . bin2hex(random_bytes(4)), max(1, $limit));
        echo 'processed: ' . $processed . "\n";

        return 0;
    }

    /** @param array<string, mixed> $config */
    private function installSchedules(array $config): int
    {
        $cfg = new Config($config);
        DatabaseConfig::fromConfig($cfg);
        $store = new PdoScheduleStore(new PdoDatabase($cfg), $cfg);
        $store->install();
        echo "scheduler storage ready\n";

        return 0;
    }

    /** @param array<string, mixed> $config */
    private function migrate(string $root, array $config): int
    {
        $ran = $this->migrator($root, $config)->migrate();
        if ($ran === []) {
            echo "nothing to migrate\n";
            return 0;
        }
        foreach ($ran as $name) {
            echo "migrated: {$name}\n";
        }
        return 0;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $options
     */
    private function rollback(string $root, array $config, array $options): int
    {
        $steps = (int) ($options['argument'] ?? 1);
        $rolled = $this->migrator($root, $config)->rollback($steps > 0 ? $steps : 1);
        if ($rolled === []) {
            echo "nothing to rollback\n";
            return 0;
        }
        foreach ($rolled as $name) {
            echo "rolled back: {$name}\n";
        }
        return 0;
    }

    /** @param array<string, mixed> $config */
    private function status(string $root, array $config): int
    {
        $rows = $this->migrator($root, $config)->status();
        if ($rows === []) {
            echo "no migrations\n";
            return 0;
        }
        foreach ($rows as $row) {
            $state = match ($row['status']) {
                'applied' => '[applied]',
                'missing' => '[missing file]',
                default => '[pending]',
            };
            $batch = $row['batch'] !== null ? ' batch ' . $row['batch'] : '';
            echo $state . $batch . ' ' . $row['name'] . "\n";
        }
        return 0;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $options
     */
    private function make(string $root, array $config, array $options): int
    {
        $slug = $this->slug($options);
        if ($slug === null) {
            return 2;
        }

        $dir = $this->migrationsPath($root, $config);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            fwrite(STDERR, 'error: cannot create ' . $dir . "\n");
            return 1;
        }

        $timestamp = gmdate('Ymd_His');
        [$file, $dedupSuffix] = $this->uniquePath($dir, $timestamp . '_' . $slug . '.php');
        $class = self::migrationClassName($slug, str_replace('_', '', $timestamp), $dedupSuffix);
        $template = $this->phpTemplate($class);
        if (file_put_contents($file, $template) === false) {
            fwrite(STDERR, 'error: cannot write ' . $file . "\n");
            return 1;
        }
        echo 'created: ' . $this->relative($root, $file) . "\n";
        return 0;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $options
     */
    private function makeSql(string $root, array $config, array $options): int
    {
        $slug = $this->slug($options);
        if ($slug === null) {
            return 2;
        }

        $dir = $this->migrationsPath($root, $config);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            fwrite(STDERR, 'error: cannot create ' . $dir . "\n");
            return 1;
        }

        [$file] = $this->uniquePath($dir, gmdate('Ymd_His') . '_' . $slug . '.sql');
        $template = "-- migrate:up\n-- Name: {$slug}\n-- migrate:down\n";
        if (file_put_contents($file, $template) === false) {
            fwrite(STDERR, 'error: cannot write ' . $file . "\n");
            return 1;
        }
        echo 'created: ' . $this->relative($root, $file) . "\n";
        return 0;
    }

    /** @param array<string, mixed> $options */
    private function slug(array $options): ?string
    {
        $name = $options['argument'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            fwrite(STDERR, "error: migration name is required\n");
            return null;
        }
        $slug = strtolower((string) preg_replace('/[^a-z0-9]+/i', '_', trim($name)));
        $slug = trim($slug, '_');
        if ($slug === '') {
            fwrite(STDERR, "error: invalid migration name\n");
            return null;
        }

        return $slug;
    }

    private static function pascalCase(string $slug): string
    {
        $parts = array_filter(explode('_', $slug), static fn (string $part): bool => $part !== '');

        return implode('', array_map(static fn (string $part): string => ucfirst($part), $parts));
    }

    private static function migrationClassName(string $slug, string $timestamp, ?int $dedupSuffix): string
    {
        $base = self::pascalCase($slug);
        if ($base === '' || ctype_digit($base[0])) {
            $base = 'Migration' . $base;
        }
        $suffix = $dedupSuffix === null ? '' : '_' . $dedupSuffix;

        return $base . $timestamp . $suffix;
    }

    /** @return array{0: string, 1: ?int} */
    private function uniquePath(string $dir, string $filename): array
    {
        // Never overwrite an existing migration (two makes in one second).
        $path = $dir . '/' . $filename;
        if (!is_file($path)) {
            return [$path, null];
        }
        $stem = (string) preg_replace('/\.[^.]+$/', '', $filename);
        $extension = (string) substr($filename, (int) strrpos($filename, '.'));
        $suffix = 2;
        while (is_file($dir . '/' . $stem . '_' . $suffix . $extension)) {
            $suffix++;
        }

        return [$dir . '/' . $stem . '_' . $suffix . $extension, $suffix];
    }

    private function phpTemplate(string $class): string
    {
        $template = <<<'PHP'
<?php

declare(strict_types=1);

use Stride\Db\Database;
use Stride\Db\Migration\Migration;
use Stride\Db\Schema\SchemaBuilder;
use Stride\Db\Schema\TableDefinition;

final class CLASSNAME implements Migration {
    public function up(Database $db): void
    {
        $schema = SchemaBuilder::forDatabase($db);
        $schema->createTable('notes', static function (TableDefinition $table): void {
            $table->id();
            $table->string('body');
        });
    }

    public function down(Database $db): void
    {
        SchemaBuilder::forDatabase($db)->dropTable('notes');
    }
}

return new CLASSNAME();

PHP . "\n";

        return str_replace('CLASSNAME', $class, $template);
    }

    /** @param array<string, mixed> $config */
    private function migrator(string $root, array $config): Migrator
    {
        $cfg = new Config($config);
        // fail fast with a clear error if the database config is missing/invalid
        DatabaseConfig::fromConfig($cfg);
        $db = new PdoDatabase($cfg);

        return new Migrator($db, $this->migrationsPath($root, $config));
    }

    /** @param array<string, mixed> $config */
    private function migrationsPath(string $root, array $config): string
    {
        $path = $config['database']['migrations'] ?? 'database/migrations';
        if (!is_string($path) || $path === '') {
            $path = 'database/migrations';
        }
        if (str_starts_with($path, '/')) {
            return $path;
        }
        return rtrim($root, '/') . '/' . ltrim($path, '/');
    }

    private function relative(string $root, string $file): string
    {
        $root = rtrim($root, '/') . '/';
        return str_starts_with($file, $root) ? substr($file, strlen($root)) : $file;
    }
}
