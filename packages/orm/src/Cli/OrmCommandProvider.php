<?php

declare(strict_types=1);

namespace Stride\Orm\Cli;

use ReflectionClass;
use Stride\Cli\CommandProvider;
use Stride\Compiler\Diagnostics;
use Stride\Compiler\Discovery;
use Stride\Compiler\GeneratorContext;
use Stride\Compiler\ProjectAutoloader;
use Stride\Config\Config;
use Stride\Db\DatabaseConfig;
use Stride\Db\PdoDatabase;
use Stride\Orm\Attributes\Entity;
use Stride\Orm\Codegen\ClientGenerator;
use Stride\Orm\MetadataFactory;
use Stride\Orm\Schema\SchemaDiff;
use Stride\Orm\Schema\SchemaInspectors;
use Throwable;

/**
 * CLI commands for stride/orm, registered like the db provider:
 *
 *   'cli' => ['providers' => [
 *       \Stride\Db\Cli\DbCommandProvider::class,
 *       \Stride\Orm\Cli\OrmCommandProvider::class,
 *   ]],
 *
 * Commands:
 *   orm:generate                (re)generate the typed ORM client
 *   orm:generate-migration NAME diff entities against the database and
 *                               write a PHP migration for the changes
 */
final class OrmCommandProvider implements CommandProvider
{
    /** @return list<array{name: string, description: string}> */
    public function commands(): array
    {
        return [
            ['name' => 'orm:generate', 'description' => 'Generate the typed ORM client from entities'],
            ['name' => 'orm:generate-migration', 'description' => 'Generate a migration from entity diffs (argument: name)'],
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
                'orm:generate' => $this->generateClient($root, $config),
                'orm:generate-migration' => $this->generateMigration($root, $config, $options),
                default => 2,
            };
        } catch (Throwable $e) {
            fwrite(STDERR, 'error: ' . $e->getMessage() . "\n");

            return 1;
        }
    }

    /** @param array<string, mixed> $config */
    private function generateClient(string $root, array $config): int
    {
        $context = $this->context($root, $config);
        $files = (new ClientGenerator())->generate($context);
        $diagnostics = $context->diagnostics;
        if ($diagnostics->hasErrors()) {
            foreach ($diagnostics->all() as $diagnostic) {
                fwrite(STDERR, 'error: ' . $diagnostic->format() . "\n");
            }

            return 1;
        }
        foreach ($files as $path => $contents) {
            $target = rtrim($root, '/') . '/' . $path;
            $directory = dirname($target);
            if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
                fwrite(STDERR, 'error: cannot create ' . $directory . "\n");

                return 1;
            }
            if (file_put_contents($target, $contents) === false) {
                fwrite(STDERR, 'error: cannot write ' . $target . "\n");

                return 1;
            }
            echo 'created: ' . $path . "\n";
        }

        return 0;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $options
     */
    private function generateMigration(string $root, array $config, array $options): int
    {
        $name = $options['argument'] ?? null;
        if (!is_string($name) || trim($name) === '') {
            fwrite(STDERR, "error: migration name is required\n");

            return 2;
        }
        $slug = trim(strtolower((string) preg_replace('/[^a-z0-9]+/i', '_', trim($name))), '_');
        if ($slug === '') {
            fwrite(STDERR, "error: invalid migration name\n");

            return 2;
        }

        $entities = $this->entities($root, $config);
        if ($entities === []) {
            fwrite(STDERR, "error: no entities found (mark classes with #[Entity] or list them in orm.entities)\n");

            return 1;
        }
        $metadataByEntity = [];
        foreach ($entities as $entityClass) {
            $metadataByEntity[$entityClass] = MetadataFactory::fromClass($entityClass);
        }
        // Relations must target registered entities for diff ordering.
        foreach ($metadataByEntity as $metadata) {
            foreach (($metadata['relations'] ?? []) as $relation) {
                $target = (string) ($relation['target'] ?? '');
                if (!isset($metadataByEntity[$target])) {
                    $metadataByEntity[$target] = MetadataFactory::fromClass($target);
                }
            }
        }

        $cfg = new Config($config);
        DatabaseConfig::fromConfig($cfg); // fail fast with a clear error
        $db = new PdoDatabase($cfg);
        $inspected = SchemaInspectors::forDatabase($db)->inspect($db);
        $dialectName = SchemaInspectors::dialectName($db);
        $diff = SchemaDiff::diff($metadataByEntity, $inspected, $dialectName);

        foreach ($diff['warnings'] as $warning) {
            echo 'warning: ' . $warning . "\n";
        }
        if ($diff['unsupported'] !== []) {
            foreach ($diff['unsupported'] as $problem) {
                fwrite(STDERR, 'error: ' . $problem . "\n");
            }
            fwrite(STDERR, "error: write this migration by hand with db:make, then re-run\n");

            return 2;
        }
        if ($diff['operations'] === []) {
            echo "no schema changes detected\n";

            return 0;
        }

        $migrationsPath = $config['database']['migrations'] ?? 'database/migrations';
        if (!is_string($migrationsPath) || $migrationsPath === '') {
            $migrationsPath = 'database/migrations';
        }
        $dir = str_starts_with($migrationsPath, '/')
            ? $migrationsPath
            : rtrim($root, '/') . '/' . ltrim($migrationsPath, '/');
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            fwrite(STDERR, 'error: cannot create ' . $dir . "\n");

            return 1;
        }

        $timestamp = gmdate('Ymd_His');
        $filename = $timestamp . '_' . $slug . '.php';
        [$file, $dedupSuffix] = $this->uniquePath($dir, $filename);
        $class = self::migrationClassName($slug, str_replace('_', '', $timestamp), $dedupSuffix);
        $template = $this->migrationTemplate($class, $diff['operations'], $metadataByEntity);
        if (file_put_contents($file, $template) === false) {
            fwrite(STDERR, 'error: cannot write ' . $file . "\n");

            return 1;
        }
        foreach ($diff['operations'] as $operation) {
            echo 'change: ' . self::describeOperation($operation) . "\n";
        }
        echo 'created: ' . $this->relative($root, $file) . "\n";

        return 0;
    }

    /** @param array<string, mixed> $config */
    private function context(string $root, array $config): GeneratorContext
    {
        $autoloader = new ProjectAutoloader(rtrim($root, '/'), $config);
        $autoloader->register();
        $discovered = (new Discovery())->scan($autoloader->paths($config));

        return new GeneratorContext(
            root: rtrim($root, '/'),
            config: $config,
            discovered: $discovered,
            diagnostics: new Diagnostics(),
        );
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    private function entities(string $root, array $config): array
    {
        $ormConfig = is_array($config['orm'] ?? null) ? $config['orm'] : [];
        $configured = $ormConfig['entities'] ?? null;
        if (is_array($configured) && $configured !== []) {
            $entities = [];
            foreach ($configured as $entity) {
                if (is_string($entity)) {
                    $entities[] = $entity;
                }
            }

            return $entities;
        }

        $context = $this->context($root, $config);
        $entities = [];
        foreach ($context->discovered as $discovered) {
            if ($discovered->kind === 'class' && class_exists($discovered->class)
                && (new ReflectionClass($discovered->class))->getAttributes(Entity::class) !== []) {
                $entities[] = $discovered->class;
            }
        }
        sort($entities);

        return $entities;
    }

    /**
     * @param list<array<string, mixed>> $operations
     * @param array<string, array<string, mixed>> $metadataByEntity
     */
    private function migrationTemplate(string $class, array $operations, array $metadataByEntity): string
    {
        $up = [];
        foreach ($operations as $operation) {
            if (($operation['op'] ?? null) === 'createTable') {
                $up[] = $this->createTableCode($operation['metadata'], $metadataByEntity);
            } elseif (($operation['op'] ?? null) === 'addColumn') {
                $up[] = '        $schema->addColumn('
                    . var_export((string) $operation['table'], true) . ', '
                    . $this->columnCodeArguments($operation['column']) . ');';
            }
        }

        $down = [];
        foreach (array_reverse($operations) as $operation) {
            if (($operation['op'] ?? null) === 'createTable') {
                $down[] = '        $schema->dropTable(' . var_export((string) $operation['metadata']['table'], true) . ');';
            } elseif (($operation['op'] ?? null) === 'addColumn') {
                $down[] = '        $schema->dropColumn('
                    . var_export((string) $operation['table'], true) . ', '
                    . var_export((string) $operation['column']['column'], true) . ');';
            }
        }

        $lines = [];
        $lines[] = '<?php';
        $lines[] = '';
        $lines[] = 'declare(strict_types=1);';
        $lines[] = '';
        $lines[] = '// Generated by `stride orm:generate-migration` from entity metadata.';
        $lines[] = '// Review before applying; edit freely (applied migrations are ledgered by name).';
        $lines[] = '';
        $lines[] = 'use Stride\\Db\\Database;';
        $lines[] = 'use Stride\\Db\\Migration\\Migration;';
        $lines[] = 'use Stride\\Db\\Schema\\SchemaBuilder;';
        $lines[] = 'use Stride\\Db\\Schema\\TableDefinition;';
        $lines[] = '';
        $lines[] = 'final class ' . $class . ' implements Migration';
        $lines[] = '{';
        $lines[] = '    public function up(Database $db): void';
        $lines[] = '    {';
        $lines[] = '        $schema = SchemaBuilder::forDatabase($db);';
        foreach ($up as $statement) {
            $lines[] = $statement;
        }
        $lines[] = '    }';
        $lines[] = '';
        $lines[] = '    public function down(Database $db): void';
        $lines[] = '    {';
        $lines[] = '        $schema = SchemaBuilder::forDatabase($db);';
        foreach ($down as $statement) {
            $lines[] = $statement;
        }
        $lines[] = '    }';
        $lines[] = '}';
        $lines[] = '';
        $lines[] = 'return new ' . $class . '();';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $metadata
     * @param array<string, array<string, mixed>> $metadataByEntity
     */
    private function createTableCode(array $metadata, array $metadataByEntity): string
    {
        $table = (string) $metadata['table'];
        $lines = [];
        $lines[] = '        $schema->createTable(' . var_export($table, true) . ', static function (TableDefinition $table): void {';
        $columns = $metadata['columns'] ?? [];
        $idProperty = (string) ($metadata['id'] ?? '');
        $declaredColumns = [];
        foreach ($columns as $property => $column) {
            $declaredColumns[(string) $column['column']] = true;
            if ((string) $property === $idProperty) {
                if ((bool) ($metadata['idGenerated'] ?? true)) {
                    $lines[] = '            $table->id(' . var_export((string) $column['column'], true) . ');';
                } else {
                    $lines[] = '            $table->' . $this->columnMethodCall($column);
                    $lines[] = '            $table->primaryKey(' . var_export((string) $column['column'], true) . ');';
                }
                continue;
            }
            $lines[] = '            $table->' . $this->columnMethodCall($column);
        }
        foreach (($metadata['relations'] ?? []) as $relation) {
            if (($relation['kind'] ?? null) !== 'manyToOne') {
                continue;
            }
            $fkColumn = (string) $relation['column'];
            $targetMeta = $metadataByEntity[(string) $relation['target']] ?? null;
            if (!is_array($targetMeta)) {
                continue;
            }
            $targetTable = (string) ($targetMeta['table'] ?? '');
            if ($targetTable === '') {
                continue;
            }
            $targetIdProperty = (string) ($targetMeta['id'] ?? 'id');
            $targetIdMeta = $targetMeta['columns'][$targetIdProperty] ?? null;
            $targetIdColumn = is_array($targetIdMeta) ? (string) ($targetIdMeta['column'] ?? 'id') : 'id';
            $targetIdType = is_array($targetIdMeta) ? (string) ($targetIdMeta['type'] ?? 'integer') : 'integer';
            if (isset($declaredColumns[$fkColumn])) {
                $lines[] = '            $table->foreign(' . var_export($fkColumn, true) . ', ' . var_export($targetTable, true)
                    . ($targetIdColumn === 'id' ? '' : ', ' . var_export($targetIdColumn, true)) . ');';
            } elseif ($targetIdType === 'integer' && $targetIdColumn === 'id') {
                $options = (bool) ($relation['nullable'] ?? false) ? '->nullable()' : '';
                $lines[] = '            $table->foreignId(' . var_export($fkColumn, true) . ', ' . var_export($targetTable, true) . ')' . $options . ';';
            } else {
                $fkDef = is_array($targetIdMeta) ? $targetIdMeta : ['type' => 'integer'];
                $fkDef['column'] = $fkColumn;
                $fkDef['nullable'] = (bool) ($relation['nullable'] ?? false);
                $fkDef['unique'] = false;
                $fkDef['hasDefault'] = false;
                $fkDef['default'] = null;
                $lines[] = '            $table->' . $this->columnMethodCall($fkDef);
                $lines[] = '            $table->foreign(' . var_export($fkColumn, true) . ', ' . var_export($targetTable, true)
                    . ($targetIdColumn === 'id' ? '' : ', ' . var_export($targetIdColumn, true)) . ');';
            }
        }
        $lines[] = '        });';

        return implode("\n", $lines);
    }

    /** @param array<string, mixed> $column */
    private function columnMethodCall(array $column): string
    {
        $name = var_export((string) $column['column'], true);
        $options = $this->columnOptionsCode($column);
        $type = (string) $column['type'];

        return match ($type) {
            'string' => 'string(' . $name . ', ' . (is_int($column['length'] ?? null) ? (string) $column['length'] : '255')
                . ($options !== '' ? ', ' . $options : '') . ');',
            'decimal' => 'decimal(' . $name . ', '
                . (is_int($column['precision'] ?? null) ? (string) $column['precision'] : '10') . ', '
                . (is_int($column['scale'] ?? null) ? (string) $column['scale'] : '2')
                . ($options !== '' ? ', ' . $options : '') . ');',
            'integer', 'bigint', 'text', 'boolean', 'float', 'datetime', 'date', 'json', 'binary'
                => $type . '(' . $name . ($options !== '' ? ', ' . $options : '') . ');',
            default => 'string(' . $name . ($options !== '' ? ', ' . $options : '') . ');',
        };
    }

    /**
     * Arguments for SchemaBuilder::addColumn: name, type, options.
     *
     * @param array<string, mixed> $column
     */
    private function columnCodeArguments(array $column): string
    {
        $options = $this->columnOptionsCode($column, includeSizeOptions: true);

        return var_export((string) $column['column'], true) . ', '
            . var_export((string) $column['type'], true)
            . ($options !== '' ? ', ' . $options : '');
    }

    /** @param array<string, mixed> $column */
    private function columnOptionsCode(array $column, bool $includeSizeOptions = false): string
    {
        $options = [];
        if (is_int($column['length'] ?? null) && ($includeSizeOptions || ($column['type'] ?? null) !== 'string')) {
            $options[] = "'length' => " . $column['length'];
        }
        if (is_int($column['precision'] ?? null) && ($includeSizeOptions || ($column['type'] ?? null) !== 'decimal')) {
            $options[] = "'precision' => " . $column['precision'];
        }
        if (is_int($column['scale'] ?? null) && ($includeSizeOptions || ($column['type'] ?? null) !== 'decimal')) {
            $options[] = "'scale' => " . $column['scale'];
        }
        if (($column['nullable'] ?? false) === true) {
            $options[] = "'nullable' => true";
        }
        if (($column['unique'] ?? false) === true) {
            $options[] = "'unique' => true";
        }
        if (($column['hasDefault'] ?? false) === true) {
            $options[] = "'default' => " . var_export($column['default'] ?? null, true);
        }

        return $options === [] ? '' : '[' . implode(', ', $options) . ']';
    }

    /** @param array<string, mixed> $operation */
    private static function describeOperation(array $operation): string
    {
        if (($operation['op'] ?? null) === 'createTable') {
            return 'create table ' . (string) ($operation['metadata']['table'] ?? '?');
        }

        return 'add column ' . (string) ($operation['table'] ?? '?') . '.' . (string) ($operation['column']['column'] ?? '?');
    }

    /** @return array{0: string, 1: ?int} */
    private function uniquePath(string $dir, string $filename): array
    {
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

    private static function migrationClassName(string $slug, string $timestamp, ?int $dedupSuffix): string
    {
        $parts = array_filter(explode('_', $slug), static fn (string $part): bool => $part !== '');
        $base = implode('', array_map(static fn (string $part): string => ucfirst($part), $parts));
        if ($base === '' || ctype_digit($base[0])) {
            $base = 'Migration' . $base;
        }
        $suffix = $dedupSuffix === null ? '' : '_' . $dedupSuffix;

        return $base . $timestamp . $suffix;
    }

    private function relative(string $root, string $file): string
    {
        $root = rtrim($root, '/') . '/';

        return str_starts_with($file, $root) ? substr($file, strlen($root)) : $file;
    }
}
