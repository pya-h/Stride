<?php

declare(strict_types=1);

namespace Stride\Db\Migration;

use RuntimeException;
use Stride\Db\Database;

final class Migrator
{
    public function __construct(
        private readonly Database $db,
        private readonly string $path,
        private readonly string $table = 'stride_migrations',
    ) {
    }

    /** @return list<array{name:string, batch:?int, status:string}> */
    public function status(): array
    {
        $this->ensureTable();
        $applied = $this->applied();
        $status = [];
        foreach ($this->files() as $name => $file) {
            $status[] = [
                'name' => $name,
                'batch' => $applied[$name] ?? null,
                'status' => isset($applied[$name]) ? 'applied' : 'pending',
            ];
        }
        return $status;
    }

    /** @return list<string> applied migration names */
    public function migrate(): array
    {
        $this->ensureTable();
        $applied = $this->applied();

        // Load every pending migration before running any, so a broken file
        // fails fast instead of leaving earlier migrations applied.
        $pending = [];
        foreach ($this->files() as $name => $file) {
            if (!isset($applied[$name])) {
                $pending[$name] = $this->load($file);
            }
        }

        $batch = $this->nextBatch();
        $ran = [];
        foreach ($pending as $name => $migration) {
            $this->db->transaction(function (Database $db) use ($migration, $name, $batch): void {
                $migration->up($db);
                $db->execute(
                    'INSERT INTO ' . $this->tableName() . ' (name, batch, applied_at) VALUES (?, ?, ?)',
                    [$name, $batch, gmdate('Y-m-d H:i:s')],
                );
            });
            $ran[] = $name;
        }

        return $ran;
    }

    /**
     * Roll back the last $steps migrations (default 1), newest first.
     *
     * @return list<string> rolled back migration names
     */
    public function rollback(int $steps = 1): array
    {
        $this->ensureTable();
        $steps = max($steps, 1);

        $applied = $this->applied();
        if ($applied === []) {
            return [];
        }

        // $applied is ordered by batch then id; roll back the newest ones first.
        $targets = array_reverse(array_keys($applied));
        $targets = array_slice($targets, 0, $steps);

        $files = $this->files();
        foreach ($targets as $name) {
            if (!isset($files[$name])) {
                throw new RuntimeException('Migration file missing for applied migration: ' . $name);
            }
        }

        $rolled = [];
        foreach ($targets as $name) {
            $migration = $this->load($files[$name]);
            $this->db->transaction(function (Database $db) use ($migration, $name): void {
                $migration->down($db);
                $db->execute('DELETE FROM ' . $this->tableName() . ' WHERE name = ?', [$name]);
            });
            $rolled[] = $name;
        }

        return $rolled;
    }

    private function ensureTable(): void
    {
        $driver = $this->db->connection()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $id = match (is_string($driver) ? $driver : '') {
            'pgsql' => 'id SERIAL PRIMARY KEY',
            'mysql' => 'id INTEGER PRIMARY KEY AUTO_INCREMENT',
            default => 'id INTEGER PRIMARY KEY AUTOINCREMENT',
        };

        $this->db->execute(
            'CREATE TABLE IF NOT EXISTS ' . $this->tableName() . ' ('
            . $id . ', '
            . 'name VARCHAR(255) NOT NULL, '
            . 'batch INTEGER NOT NULL, '
            . 'applied_at VARCHAR(32) NOT NULL'
            . ')'
        );
    }

    /** @return array<string, int> name => batch */
    private function applied(): array
    {
        $rows = $this->db->fetchAll('SELECT name, batch FROM ' . $this->tableName() . ' ORDER BY batch, id');
        $applied = [];
        foreach ($rows as $row) {
            $name = $row['name'] ?? null;
            $batch = $row['batch'] ?? null;
            if (is_string($name) && (is_int($batch) || is_string($batch))) {
                $applied[$name] = (int) $batch;
            }
        }
        return $applied;
    }

    private function nextBatch(): int
    {
        $row = $this->db->fetchOne('SELECT MAX(batch) AS batch FROM ' . $this->tableName());
        $max = $row['batch'] ?? 0;
        return (is_int($max) || is_string($max) ? (int) $max : 0) + 1;
    }

    /** @return array<string, string> name => absolute path */
    private function files(): array
    {
        if (!is_dir($this->path)) {
            return [];
        }
        $files = glob(rtrim($this->path, '/') . '/*.{sql,php}', GLOB_BRACE) ?: [];
        sort($files);
        $out = [];
        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }
            $name = basename($file);
            $out[$name] = $file;
        }
        return $out;
    }

    private function load(string $file): Migration
    {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if ($ext === 'php') {
            $migration = require $file;
            if ($migration instanceof Migration) {
                return $migration;
            }
            if (is_object($migration) && method_exists($migration, 'up') && method_exists($migration, 'down')) {
                /** @var Migration */
                return $migration;
            }
            throw new RuntimeException('PHP migration must return a Migration instance: ' . $file);
        }
        if ($ext === 'sql') {
            return $this->loadSql($file);
        }
        throw new RuntimeException('Unsupported migration type: ' . $file);
    }

    private function loadSql(string $file): Migration
    {
        $sql = (string) file_get_contents($file);
        [$up, $down] = $this->splitSql($sql, $file);

        return new class($up, $down) implements Migration {
            /**
             * @param list<string> $up
             * @param list<string> $down
             */
            public function __construct(
                private readonly array $up,
                private readonly array $down,
            ) {
            }

            public function up(Database $db): void
            {
                foreach ($this->up as $statement) {
                    $db->execute($statement);
                }
            }

            public function down(Database $db): void
            {
                foreach ($this->down as $statement) {
                    $db->execute($statement);
                }
            }
        };
    }

    /**
     * @return array{0:list<string>, 1:list<string>}
     */
    private function splitSql(string $sql, string $file): array
    {
        $up = [];
        $down = [];
        $section = 'up';
        foreach (preg_split('/\R/', $sql) ?: [] as $line) {
            $trim = trim($line);
            if (preg_match('/^--\s*migrate:(up|down)\s*$/i', $trim, $m) === 1) {
                $section = strtolower($m[1]);
                continue;
            }
            if ($trim === '' || str_starts_with($trim, '--')) {
                continue;
            }
            if ($section === 'down') {
                $down[] = $line;
            } else {
                $up[] = $line;
            }
        }

        $upSql = $this->statements(implode("\n", $up));
        $downSql = $this->statements(implode("\n", $down));
        if ($upSql === []) {
            throw new RuntimeException('SQL migration has no up statements: ' . $file);
        }

        return [$upSql, $downSql];
    }

    /** @return list<string> */
    private function statements(string $sql): array
    {
        $parts = preg_split('/;\s*(?:\R|$)/', trim($sql)) ?: [];
        $out = [];
        foreach ($parts as $part) {
            $stmt = trim($part);
            if ($stmt !== '') {
                $out[] = $stmt;
            }
        }
        return $out;
    }

    private function tableName(): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $this->table) !== 1) {
            throw new RuntimeException('Invalid migrations table name: ' . $this->table);
        }
        return $this->table;
    }
}
