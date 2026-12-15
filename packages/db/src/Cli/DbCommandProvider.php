<?php

declare(strict_types=1);

namespace Stride\Db\Cli;

use Stride\Cli\CommandProvider;
use Stride\Config\Config;
use Stride\Db\DatabaseConfig;
use Stride\Db\Migration\Migrator;
use Stride\Db\PdoDatabase;
use Throwable;

final class DbCommandProvider implements CommandProvider
{
    public function commands(): array
    {
        return [
            ['name' => 'db:migrate', 'description' => 'Run pending database migrations'],
            ['name' => 'db:rollback', 'description' => 'Rollback the last N migrations (argument: N, default 1)'],
            ['name' => 'db:status', 'description' => 'Show migration status'],
            ['name' => 'db:make', 'description' => 'Create a SQL migration file (argument: name)'],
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
                default => 2,
            };
        } catch (Throwable $e) {
            fwrite(STDERR, 'error: ' . $e->getMessage() . "\n");
            return 1;
        }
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
        $name = $options['argument'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            fwrite(STDERR, "error: migration name is required\n");
            return 2;
        }
        $slug = strtolower((string) preg_replace('/[^a-z0-9]+/i', '_', trim($name)));
        $slug = trim($slug, '_');
        if ($slug === '') {
            fwrite(STDERR, "error: invalid migration name\n");
            return 2;
        }

        $dir = $this->migrationsPath($root, $config);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            fwrite(STDERR, 'error: cannot create ' . $dir . "\n");
            return 1;
        }

        $file = $dir . '/' . gmdate('Ymd_His') . '_' . $slug . '.sql';
        // Never overwrite an existing migration (two makes in one second).
        $unique = $file;
        $suffix = 2;
        while (is_file($unique)) {
            $unique = $dir . '/' . gmdate('Ymd_His') . '_' . $slug . '_' . $suffix . '.sql';
            $suffix++;
        }
        $file = $unique;
        $template = "-- migrate:up\n-- Name: {$slug}\n-- migrate:down\n";
        if (file_put_contents($file, $template) === false) {
            fwrite(STDERR, 'error: cannot write ' . $file . "\n");
            return 1;
        }
        echo 'created: ' . $this->relative($root, $file) . "\n";
        return 0;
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
