<?php

declare(strict_types=1);

namespace Stride\Db\Migration;

use RuntimeException;
use Stride\Db\Database;

final class Migrator
{
    /** @var array<string, Migration> loaded PHP migrations, keyed by real path (named classes cannot be re-required) */
    private static array $loadedMigrations = [];

    public function __construct(
        private readonly Database $db,
        private readonly string $path,
        private readonly string $table = 'stride_migrations',
    ) {}

    /** @return list<array{name:string, batch:?int, status:string}> */
    public function status(): array
    {
        $this->ensureTable();
        $applied = $this->applied();
        $status = [];
        $files = $this->files();
        foreach ($files as $name => $file) {
            $status[] = [
                'name' => $name,
                'batch' => $applied[$name] ?? null,
                'status' => isset($applied[$name]) ? 'applied' : 'pending',
            ];
        }
        // Applied migrations whose files were deleted must stay visible.
        foreach ($applied as $name => $batch) {
            if (!isset($files[$name])) {
                $status[] = ['name' => $name, 'batch' => $batch, 'status' => 'missing'];
            }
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
        $id = match ($this->db->driverName()) {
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
            . ')',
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

    /** @return array<string, string> name => absolute path, ordered by file name */
    private function files(): array
    {
        if (!is_dir($this->path)) {
            return [];
        }
        // DirectoryIterator instead of glob('*.{sql,php}'): GLOB_BRACE is
        // unavailable on some platforms (e.g. macOS/BSD glob), which would
        // silently find no migrations there.
        $out = [];
        foreach (new \DirectoryIterator($this->path) as $item) {
            if (!$item->isFile()) {
                continue;
            }
            $extension = strtolower($item->getExtension());
            if ($extension !== 'sql' && $extension !== 'php') {
                continue;
            }
            $out[$item->getFilename()] = $item->getPathname();
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    private function load(string $file): Migration
    {
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if ($ext === 'php') {
            $key = realpath($file) ?: $file;
            if (isset(self::$loadedMigrations[$key])) {
                return self::$loadedMigrations[$key];
            }
            $migration = require $file;
            if ($migration instanceof Migration) {
                return self::$loadedMigrations[$key] = $migration;
            }
            if (is_object($migration) && method_exists($migration, 'up') && method_exists($migration, 'down')) {
                /** @var Migration $migration */
                return self::$loadedMigrations[$key] = $migration;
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

        return new class (basename($file), $up, $down) implements Migration {
            /**
             * @param list<string> $up
             * @param list<string> $down
             */
            public function __construct(
                private readonly string $name,
                private readonly array $up,
                private readonly array $down,
            ) {}

            public function up(Database $db): void
            {
                foreach ($this->up as $statement) {
                    $db->execute($statement);
                }
            }

            public function down(Database $db): void
            {
                if ($this->down === []) {
                    // Rolling back would only delete the ledger row while
                    // leaving the schema changed. Refuse loudly instead.
                    throw new RuntimeException('SQL migration has no down statements, refusing to roll back: ' . $this->name);
                }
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
            if (preg_match('/^\s*--\s*migrate:(up|down)\s*$/i', $line, $m) === 1) {
                $section = strtolower($m[1]);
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

    /**
     * Split a SQL script on top-level semicolons. Semicolons inside quotes
     * (including backslash escapes and PostgreSQL dollar-quoted strings),
     * comments, or compound BEGIN ... END blocks do not split.
     *
     * @return list<string>
     */
    private function statements(string $sql): array
    {
        $statements = [];
        $buffer = '';
        $length = strlen($sql);
        $quote = null; // "'", '"', '`', or null
        $dollarTag = null;
        $inLineComment = false;
        $inBlockComment = false;
        /** @var list<string> $blockStack */
        $blockStack = [];
        $word = '';
        $prevWord = '';

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($inLineComment) {
                if ($char === "\n") {
                    $inLineComment = false;
                    $buffer .= $char;
                }
                continue;
            }
            if ($inBlockComment) {
                if ($char === '*' && $next === '/') {
                    $i++;
                    $inBlockComment = false;
                }
                continue;
            }
            if ($dollarTag !== null) {
                $tagLen = strlen($dollarTag);
                if ($char === '$' && substr($sql, $i, $tagLen) === $dollarTag) {
                    $buffer .= $dollarTag;
                    $i += $tagLen - 1;
                    $dollarTag = null;
                } else {
                    $buffer .= $char;
                }
                continue;
            }
            if ($quote !== null) {
                $buffer .= $char;
                if ($char === '\\' && $quote !== '`' && $next !== '') {
                    // mysql-style backslash escape inside string literal
                    $buffer .= $next;
                    $i++;
                    continue;
                }
                if ($char === $quote) {
                    if ($next === $quote) {
                        $buffer .= $next;
                        $i++;
                    } else {
                        $quote = null;
                    }
                }
                continue;
            }

            if ($char === '$') {
                if (preg_match('/\G\$([A-Za-z_][A-Za-z0-9_]*)?\$/', $sql, $tagMatch, 0, $i) === 1) {
                    self::flushSqlWord($word, $prevWord, $blockStack, $char);
                    $dollarTag = $tagMatch[0];
                    $buffer .= $dollarTag;
                    $i += strlen($dollarTag) - 1;
                    continue;
                }
            }
            if ($char === "'" || $char === '"' || $char === '`') {
                self::flushSqlWord($word, $prevWord, $blockStack, $char);
                $quote = $char;
                $buffer .= $char;
                continue;
            }
            if ($char === '-' && $next === '-') {
                self::flushSqlWord($word, $prevWord, $blockStack, $char);
                $inLineComment = true;
                $i++;
                continue;
            }
            if ($char === '/' && $next === '*') {
                self::flushSqlWord($word, $prevWord, $blockStack, $char);
                $inBlockComment = true;
                $i++;
                continue;
            }
            if (ctype_alpha($char) || $char === '_') {
                $word .= $char;
                $buffer .= $char;
                continue;
            }
            self::flushSqlWord($word, $prevWord, $blockStack, $char);
            if ($char === ';' && $blockStack === []) {
                $statement = trim($buffer);
                if ($statement !== '') {
                    $statements[] = $statement;
                }
                $buffer = '';
                $prevWord = '';
                continue;
            }
            $buffer .= $char;
        }
        $statement = trim($buffer);
        if ($statement !== '') {
            $statements[] = $statement;
        }

        return $statements;
    }

    /** @param list<string> $blockStack */
    private static function flushSqlWord(string &$word, string &$prevWord, array &$blockStack, string $nextChar): void
    {
        if ($word === '') {
            return;
        }
        $upper = strtoupper($word);
        if ($upper === 'BEGIN') {
            $blockStack[] = 'BEGIN';
        } elseif ($upper === 'CASE') {
            $blockStack[] = 'CASE';
        } elseif ($upper === 'IF' && $nextChar !== '(' && $prevWord !== 'END' && $prevWord !== 'EXISTS' && $prevWord !== 'NOT') {
            // only treat compound IF...END IF inside BEGIN blocks; skip IF(...) calls
            if (in_array('BEGIN', $blockStack, true)) {
                $blockStack[] = 'IF';
            }
        } elseif ($upper === 'LOOP' && $prevWord !== 'END') {
            if (in_array('BEGIN', $blockStack, true)) {
                $blockStack[] = 'LOOP';
            }
        } elseif ($upper === 'END') {
            if ($blockStack !== []) {
                array_pop($blockStack);
            }
        }
        $prevWord = $upper;
        $word = '';
    }

    private function tableName(): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $this->table) !== 1) {
            throw new RuntimeException('Invalid migrations table name: ' . $this->table);
        }
        return $this->table;
    }
}
