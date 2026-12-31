<?php

declare(strict_types=1);

namespace Stride\Orm;

use BackedEnum;
use DateTime;
use DateTimeImmutable;
use Stride\Db\Database;
use Stride\Db\Schema\Dialect;

/**
 * Typed repository for one entity.
 *
 * Entities are plain classes with public typed properties
 * (`#[Entity]`, `#[Id]`, `#[Column]`, ...). The repository hydrates them
 * without per-row reflection: column metadata is resolved once and values
 * are cast by the declared property type.
 *
 * Criteria are arrays keyed by property name (column names also work):
 *   ['email' => 'a@example.com']                       equality
 *   ['age' => ['>=', 18]]                              operator tuple
 *   ['id' => ['in', [1, 2, 3]]]                        IN list
 *   ['bio' => null]                                    IS NULL
 * Operators: =, !=, <>, >, >=, <, <=, like, not like, in, not in, between.
 *
 * @template T of object
 */
final class Repository
{
    private readonly Database $db;
    private ?Dialect $dialect = null;
    private ?string $selectPrefix = null;

    /** @var array<string, array{0: string, 1: array<string, mixed>}>|null */
    private ?array $columnLookup = null;

    private static ?\DateTimeZone $utc = null;

    /** @var \WeakMap<object, array<string, mixed>> hydrated FK column => raw DB value */
    private \WeakMap $hydratedFks;

    /** @var \WeakMap<object, array<string, true>> relation properties populated or explicitly assigned */
    private \WeakMap $loadedRelations;

    /** @var class-string<T> */
    private readonly string $entityClass;

    /**
     * @param array<string, mixed> $metadata
     * @param class-string<T> $entityClass
     */
    public function __construct(
        private readonly Orm $orm,
        private readonly array $metadata,
        string $entityClass,
    ) {
        $this->db = $orm->database();
        $this->entityClass = $entityClass;
        $this->hydratedFks = new \WeakMap();
        $this->loadedRelations = new \WeakMap();
    }

    private static function utc(): \DateTimeZone
    {
        return self::$utc ??= new \DateTimeZone('UTC');
    }

    /** Resolved lazily so constructing a repository does not force a connection. */
    private function dialect(): Dialect
    {
        return $this->dialect ??= \Stride\Db\Schema\SchemaBuilder::dialectForDriver(
            $this->db->driverName(),
        );
    }

    /** @return T|null */
    public function find(int|string $id): ?object
    {
        return $this->findOne([$this->idProperty() => $id]);
    }

    /**
     * @param array<string, mixed> $where
     * @param list<string> $with relation property names to eager-load (one level, batched)
     * @return T|null
     */
    public function findOne(array $where = [], array $with = []): ?object
    {
        $rows = $this->select($where, [], 1, 0);
        if ($rows === []) {
            return null;
        }
        $entity = $this->hydrate($rows[0]);
        if ($with !== []) {
            $this->loadRelations([$entity], [$rows[0]], $with);
        }

        return $entity;
    }

    /**
     * @param array<string, mixed> $where
     * @param array<string, string> $orderBy property/column => 'asc'|'desc'
     * @param list<string> $with
     * @return list<T>
     */
    public function findMany(array $where = [], array $orderBy = [], ?int $limit = null, int $offset = 0, array $with = []): array
    {
        $rows = $this->select($where, $orderBy, $limit, $offset);
        $entities = [];
        foreach ($rows as $row) {
            $entities[] = $this->hydrate($row);
        }
        if ($with !== [] && $entities !== []) {
            $this->loadRelations($entities, $rows, $with);
        }

        /** @var list<T> $entities */
        return $entities;
    }

    /**
     * @param list<string> $with
     * @return list<T>
     */
    public function findAll(array $with = []): array
    {
        return $this->findMany([], [], null, 0, $with);
    }

    /**
     * Insert a new row from an array of properties or an entity object.
     *
     * @param T|array<string, mixed> $data
     * @return T
     */
    public function create(array|object $data): object
    {
        $entity = is_object($data) ? $data : $this->make($data);
        if (!$entity instanceof $this->entityClass) {
            throw new OrmException('Expected an instance of ' . $this->entityClass . ', got ' . $entity::class);
        }
        $this->touch($entity, creating: true);

        return $this->insertEntity($entity);
    }

    /**
     * Insert when the entity has no id yet, otherwise update it.
     *
     * @param T $entity
     * @return T
     */
    public function save(object $entity): object
    {
        if (!$entity instanceof $this->entityClass) {
            throw new OrmException('Expected an instance of ' . $this->entityClass . ', got ' . $entity::class);
        }
        $id = $this->idValue($entity);
        $this->touch($entity, creating: $id === null);

        if ($id === null) {
            return $this->insertEntity($entity);
        }
        $updated = $this->updateEntity($entity);
        // MySQL reports 0 affected rows for an UPDATE that changes nothing;
        // only insert when the row is actually gone.
        if ($updated === 0 && !$this->exists([$this->idProperty() => $id])) {
            $this->touch($entity, creating: true);

            return $this->insertEntity($entity);
        }

        return $entity;
    }

    /**
     * Update by id (with a data array) or save an entity object.
     *
     * @param array<string, mixed> $data
     * @return T
     */
    public function update(int|string|object $entityOrId, array $data = []): object
    {
        if (is_object($entityOrId)) {
            if (!$entityOrId instanceof $this->entityClass) {
                throw new OrmException('Expected an instance of ' . $this->entityClass . ', got ' . $entityOrId::class);
            }
            if ($data !== []) {
                $this->applyData($entityOrId, $data);
            }

            return $this->save($entityOrId);
        }
        $entity = $this->find($entityOrId);
        if ($entity === null) {
            throw new OrmException('Cannot update missing ' . $this->entityClass . ' #' . $entityOrId);
        }
        $this->applyData($entity, $data);

        return $this->save($entity);
    }

    public function delete(int|string|object $entityOrId): bool
    {
        if (is_object($entityOrId) && !$entityOrId instanceof $this->entityClass) {
            throw new OrmException('Expected an instance of ' . $this->entityClass . ', got ' . $entityOrId::class);
        }
        $id = is_object($entityOrId) ? $this->idValue($entityOrId) : $entityOrId;
        if ($id === null) {
            return false;
        }
        $column = $this->columnName($this->idProperty());

        return $this->db->execute(
            'DELETE FROM ' . $this->dialect()->quoteIdentifier($this->table()) . ' WHERE ' . $this->dialect()->quoteIdentifier($column) . ' = ?',
            [$id],
        ) > 0;
    }

    /** @param array<string, mixed> $where */
    public function count(array $where = []): int
    {
        [$fragment, $params] = $this->compileWhere($where);
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS c FROM ' . $this->dialect()->quoteIdentifier($this->table())
            . ($fragment !== '' ? ' WHERE ' . $fragment : ''),
            $params,
        );

        return (int) ($row['c'] ?? 0);
    }

    /** @param array<string, mixed> $where */
    public function exists(array $where = []): bool
    {
        [$fragment, $params] = $this->compileWhere($where);
        $row = $this->db->fetchOne(
            'SELECT 1 FROM ' . $this->dialect()->quoteIdentifier($this->table())
            . ($fragment !== '' ? ' WHERE ' . $fragment : '')
            . ' LIMIT 1',
            $params,
        );

        return $row !== null;
    }

    // ------------------------------------------------------------------ SQL

    /**
     * @param array<string, mixed> $where
     * @param array<string, string> $orderBy
     * @return list<array<string, mixed>>
     */
    private function select(array $where, array $orderBy, ?int $limit, int $offset): array
    {
        [$fragment, $params] = $this->compileWhere($where);
        if ($this->selectPrefix === null) {
            $dialect = $this->dialect();
            $columns = [];
            $selected = [];
            foreach ($this->metadata['columns'] as $column) {
                $colName = (string) $column['column'];
                $columns[] = $dialect->quoteIdentifier($colName);
                $selected[$colName] = true;
            }
            foreach (($this->metadata['relations'] ?? []) as $relation) {
                if (($relation['kind'] ?? null) === 'manyToOne' && is_string($relation['column'] ?? null)
                    && !isset($selected[$relation['column']])) {
                    $columns[] = $dialect->quoteIdentifier($relation['column']);
                    $selected[$relation['column']] = true;
                }
            }
            $this->selectPrefix = 'SELECT ' . implode(', ', $columns)
                . ' FROM ' . $dialect->quoteIdentifier($this->table());
        }
        $sql = $this->selectPrefix;
        if ($fragment !== '') {
            $sql .= ' WHERE ' . $fragment;
        }
        if ($orderBy !== []) {
            $parts = [];
            foreach ($orderBy as $property => $direction) {
                $direction = strtoupper((string) $direction);
                if ($direction !== 'ASC' && $direction !== 'DESC') {
                    throw new OrmException('Invalid sort direction for ' . $property . ': ' . $direction);
                }
                $parts[] = $this->dialect()->quoteIdentifier($this->columnName((string) $property)) . ' ' . $direction;
            }
            $sql .= ' ORDER BY ' . implode(', ', $parts);
        }
        if ($limit !== null) {
            // Inlined as validated integers: bound LIMIT parameters are not
            // portable across PDO drivers with native prepares.
            $sql .= ' LIMIT ' . max(0, $limit);
            if ($offset > 0) {
                $sql .= ' OFFSET ' . max(0, $offset);
            }
        } elseif ($offset > 0) {
            $sql .= match ($this->dialect()->name()) {
                'mysql' => ' LIMIT 18446744073709551615 OFFSET ' . max(0, $offset),
                'pgsql' => ' OFFSET ' . max(0, $offset),
                default => ' LIMIT -1 OFFSET ' . max(0, $offset),
            };
        }

        return $this->db->fetchAll($sql, $params);
    }

    /**
     * @param array<string, mixed> $where
     * @return array{0: string, 1: list<mixed>}
     */
    private function compileWhere(array $where): array
    {
        $parts = [];
        $params = [];
        foreach ($where as $key => $value) {
            [$column, $columnDef] = $this->resolveColumn((string) $key);
            $quoted = $this->dialect()->quoteIdentifier($column);

            if ($value === null) {
                $parts[] = $quoted . ' IS NULL';
                continue;
            }
            if (is_array($value) && array_is_list($value) && isset($value[0]) && is_string($value[0])
                && in_array(strtolower($value[0]), ['=', '!=', '<>', '>', '>=', '<', '<=', 'like', 'not like', 'in', 'not in', 'between'], true)) {
                $operator = strtolower($value[0]);
                if (!array_key_exists(1, $value)) {
                    throw new OrmException("Operator '{$operator}' requires a value for {$key}.");
                }
                $operand = $value[1];
                if ($operand === null) {
                    if ($operator === '=') {
                        $parts[] = $quoted . ' IS NULL';
                        continue;
                    }
                    if ($operator === '!=' || $operator === '<>') {
                        $parts[] = $quoted . ' IS NOT NULL';
                        continue;
                    }
                }
                if ($operator === 'in' || $operator === 'not in') {
                    if (!is_array($operand)) {
                        throw new OrmException("{$operator} expects an array of values for {$key}");
                    }
                    if ($operand === []) {
                        $parts[] = $operator === 'in' ? '1 = 0' : '1 = 1';
                        continue;
                    }
                    $placeholders = [];
                    foreach ($operand as $item) {
                        $placeholders[] = '?';
                        $params[] = $this->convertValue($item, $columnDef);
                    }
                    $parts[] = $quoted . ($operator === 'in' ? ' IN (' : ' NOT IN (') . implode(', ', $placeholders) . ')';
                    continue;
                }
                if ($operator === 'between') {
                    if (!is_array($operand) || count($operand) < 2) {
                        throw new OrmException('between expects [min, max] for ' . $key);
                    }
                    $pair = array_values($operand);
                    $parts[] = $quoted . ' BETWEEN ? AND ?';
                    $params[] = $this->convertValue($pair[0], $columnDef);
                    $params[] = $this->convertValue($pair[1], $columnDef);
                    continue;
                }
                $parts[] = $quoted . ' ' . strtoupper($operator) . ' ?';
                $params[] = $this->convertValue($operand, $columnDef);
                continue;
            }
            if (is_array($value)) {
                throw new OrmException(
                    'Invalid criteria for ' . $key . ': an array must be an operator list such as ["in", [1, 2]]',
                );
            }

            $parts[] = $quoted . ' = ?';
            $params[] = $this->convertValue($value, $columnDef);
        }

        return [implode(' AND ', $parts), $params];
    }

    /** @return array{0: string, 1: array<string, mixed>} column name, column definition */
    private function resolveColumn(string $key): array
    {
        if ($this->columnLookup === null) {
            $lookup = [];
            $columns = $this->metadata['columns'];
            foreach ($columns as $property => $column) {
                $colName = (string) $column['column'];
                $lookup[$property] = [$colName, $column];
                $lookup[$colName] ??= [$colName, $column];
            }
            foreach (($this->metadata['relations'] ?? []) as $property => $relation) {
                if (($relation['kind'] ?? null) !== 'manyToOne') {
                    continue;
                }
                $fk = (string) $relation['column'];
                $entry = $lookup[$fk] ?? [$fk, ['column' => $fk, 'type' => 'integer', 'phpType' => 'int']];
                $lookup[$fk] ??= $entry;
                $lookup[$property] ??= $entry;
            }
            $this->columnLookup = $lookup;
        }

        if (isset($this->columnLookup[$key])) {
            return $this->columnLookup[$key];
        }

        throw new OrmException(
            'Unknown property or column \'' . $key . '\' for ' . $this->entityClass
            . '. Known: ' . implode(', ', array_keys($this->metadata['columns'])),
        );
    }

    private function columnName(string $key): string
    {
        return $this->resolveColumn($key)[0];
    }

    // ------------------------------------------------------------- hydration

    /**
     * @param array<string, mixed> $row
     * @return T
     */
    private function hydrate(array $row): object
    {
        $class = $this->entityClass;
        $entity = new $class();
        foreach ($this->metadata['columns'] as $column) {
            $columnName = (string) $column['column'];
            if (!array_key_exists($columnName, $row)) {
                continue;
            }
            $entity->{$column['property']} = $this->cast($row[$columnName], $column);
        }
        $relations = $this->metadata['relations'] ?? [];
        if ($relations !== []) {
            $fks = [];
            foreach ($relations as $relation) {
                if (($relation['kind'] ?? null) === 'manyToOne' && is_string($relation['column'] ?? null)) {
                    $fkColumn = $relation['column'];
                    if (array_key_exists($fkColumn, $row)) {
                        $fks[$fkColumn] = $row[$fkColumn];
                    }
                }
            }
            if ($fks !== []) {
                $this->hydratedFks[$entity] = $fks;
            }
        }

        return $entity;
    }

    /** @param array<string, mixed> $column */
    private function cast(mixed $value, array $column): mixed
    {
        if ($value === null) {
            return null;
        }
        $phpType = (string) ($column['phpType'] ?? 'string');
        $enumBacking = $column['enumBacking'] ?? null;
        if ($enumBacking !== null) {
            $key = $enumBacking === 'int' ? (int) $value : (string) $value;

            return $phpType::from($key);
        }

        return match ($phpType) {
            'int' => (int) $value,
            'float' => (float) $value,
            'bool' => self::toBool($value),
            'array' => self::decodeJson($value, $column, true),
            'string' => ($column['type'] ?? null) === 'json' ? $value : (is_scalar($value) ? (string) $value : $value),
            'DateTimeImmutable', 'DateTimeInterface' => new DateTimeImmutable((string) $value, self::utc()),
            'DateTime' => new DateTime((string) $value, self::utc()),
            default => ($column['type'] ?? null) === 'json'
                ? self::decodeJson($value, $column, false)
                : $value,
        };
    }

    private static function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (is_float($value)) {
            return $value != 0.0;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 't', 'yes', 'y', 'on'], true);
        }

        return (bool) $value;
    }

    /**
     * @param array<string, mixed> $column
     */
    private static function decodeJson(mixed $value, array $column, bool $requireArray): mixed
    {
        $columnName = (string) ($column['column'] ?? '?');
        if (!is_string($value)) {
            if ($requireArray && !is_array($value)) {
                throw new OrmException('Column ' . $columnName . ' expects a JSON array, got ' . get_debug_type($value));
            }

            return $value;
        }

        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new OrmException('Invalid JSON in column ' . $columnName . ': ' . $error->getMessage(), 0, $error);
        }
        if ($requireArray && !is_array($decoded)) {
            throw new OrmException('Column ' . $columnName . ' expects a JSON array, got ' . get_debug_type($decoded));
        }

        return $decoded;
    }

    /**
     * @param list<object> $entities
     * @param list<array<string, mixed>> $rows source rows aligned with $entities
     * @param list<string> $with
     */
    private function loadRelations(array $entities, array $rows, array $with): void
    {
        $relations = $this->metadata['relations'] ?? [];
        $resolved = [];
        foreach ($with as $name) {
            $relation = $relations[$name] ?? null;
            if (!is_array($relation)) {
                throw new OrmException('Unknown relation \'' . $name . '\' on ' . $this->entityClass);
            }
            $resolved[$name] = $relation;
        }

        $inTransaction = method_exists($this->db, 'inTransaction') && $this->db->inTransaction();
        $canFanOut = count($resolved) > 1
            && !$inTransaction
            && !($this->db instanceof \Stride\Db\PdoDatabase)
            && class_exists(\Stride\Async\Async::class, false)
            && \Stride\Async\Async::isAsync();

        if ($canFanOut) {
            $tasks = [];
            foreach ($resolved as $name => $relation) {
                $tasks[$name] = function () use ($entities, $rows, $name, $relation): void {
                    if ($relation['kind'] === 'manyToOne') {
                        $this->loadManyToOne($entities, $rows, $name, $relation);
                    } elseif ($relation['kind'] === 'oneToMany') {
                        $this->loadOneToMany($entities, $name, $relation);
                    }
                };
            }
            \Stride\Async\Async::all($tasks);

            return;
        }

        foreach ($resolved as $name => $relation) {
            if ($relation['kind'] === 'manyToOne') {
                $this->loadManyToOne($entities, $rows, $name, $relation);
            } elseif ($relation['kind'] === 'oneToMany') {
                $this->loadOneToMany($entities, $name, $relation);
            }
        }
    }

    /**
     * @param list<object> $entities
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed> $relation
     */
    private function loadManyToOne(array $entities, array $rows, string $name, array $relation): void
    {
        $fkColumn = (string) $relation['column'];
        $targetRepository = $this->orm->repositoryForName((string) $relation['target']);
        $ids = [];
        foreach ($rows as $row) {
            $value = $row[$fkColumn] ?? null;
            if ($value !== null) {
                $ids[(string) $value] = $value;
            }
        }
        $targets = [];
        if ($ids !== []) {
            $targetIdProperty = $targetRepository->idProperty();
            foreach ($targetRepository->findMany([$targetIdProperty => ['in', array_values($ids)]]) as $target) {
                $targets[(string) $targetRepository->idValue($target)] = $target;
            }
        }
        foreach ($entities as $index => $entity) {
            $value = $rows[$index][$fkColumn] ?? null;
            if ($value === null) {
                if (!($relation['nullable'] ?? true)) {
                    throw new OrmException(
                        'Relation ' . $this->entityClass . '::$' . $name . ' is not nullable but the foreign key is null.',
                    );
                }
                $entity->{$name} = null;
                $this->markRelationLoaded($entity, $name);
                continue;
            }
            $target = $targets[(string) $value] ?? null;
            if ($target === null && !($relation['nullable'] ?? true)) {
                throw new OrmException(
                    'Relation ' . $this->entityClass . '::$' . $name . ' points at missing ' . $relation['target'] . ' #' . $value . '.',
                );
            }
            $entity->{$name} = $target;
            $this->markRelationLoaded($entity, $name);
        }
    }

    private function markRelationLoaded(object $entity, string $property): void
    {
        $loaded = $this->loadedRelations->offsetExists($entity) ? $this->loadedRelations[$entity] : [];
        $loaded[$property] = true;
        $this->loadedRelations[$entity] = $loaded;
    }

    /**
     * @param list<object> $entities
     * @param array<string, mixed> $relation
     */
    private function loadOneToMany(array $entities, string $name, array $relation): void
    {
        $targetRepository = $this->orm->repositoryForName((string) $relation['target']);
        $targetMetadata = $targetRepository->metadata();
        $mappedBy = (string) ($relation['mappedBy'] ?? '');
        $inverse = ($targetMetadata['relations'] ?? [])[$mappedBy] ?? null;
        $fkColumn = is_array($inverse) ? (string) ($inverse['column'] ?? '') : '';
        if ($fkColumn === '') {
            throw new OrmException('OneToMany \'' . $name . '\' has no foreign-key column mapping.');
        }
        $ownerIds = [];
        foreach ($entities as $entity) {
            $id = $this->idValue($entity);
            if ($id !== null) {
                $ownerIds[(string) $id] = $id;
            }
        }
        $grouped = [];
        if ($ownerIds !== []) {
            // Group from the raw rows: a child without a scalar FK property
            // carries no FK value on the object itself.
            foreach ($targetRepository->selectRows([$fkColumn => ['in', array_values($ownerIds)]]) as $row) {
                $grouped[(string) ($row[$fkColumn] ?? '')][] = $targetRepository->hydrateRow($row);
            }
        }
        foreach ($entities as $entity) {
            $entity->{$name} = $grouped[(string) $this->idValue($entity)] ?? [];
        }
    }

    // --------------------------------------------------------------- writes

    /** @return T */
    private function insertEntity(object $entity): object
    {
        if (!$entity instanceof $this->entityClass) {
            throw new OrmException('Expected an instance of ' . $this->entityClass . ', got ' . $entity::class);
        }
        $id = $this->idValue($entity);
        if ($id === null && !(bool) ($this->metadata['idGenerated'] ?? true)) {
            throw new OrmException('Entity ' . $this->entityClass . ' uses a non-generated id; set it before inserting.');
        }
        $data = $this->extract($entity, includeId: $id !== null);
        if ($data === []) {
            throw new OrmException('Nothing to insert for ' . $this->entityClass . ' (no mapped values set).');
        }
        $columns = array_keys($data);
        $quotedColumns = array_map(fn (string $column): string => $this->dialect()->quoteIdentifier($column), $columns);
        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $sql = 'INSERT INTO ' . $this->dialect()->quoteIdentifier($this->table())
            . ' (' . implode(', ', $quotedColumns) . ') VALUES (' . $placeholders . ')';
        $needsGeneratedId = $id === null && (bool) ($this->metadata['idGenerated'] ?? true);
        if ($needsGeneratedId) {
            $insertedId = $this->db->insert($sql, array_values($data));
            $idColumn = $this->metadata['columns'][$this->idProperty()];
            $entity->{$this->idProperty()} = $this->cast($insertedId, $idColumn);
        } else {
            $this->db->execute($sql, array_values($data));
        }

        $relations = $this->metadata['relations'] ?? [];
        if ($relations !== []) {
            $fks = [];
            foreach ($relations as $relation) {
                if (($relation['kind'] ?? null) === 'manyToOne' && is_string($relation['column'] ?? null)) {
                    $fkColumn = $relation['column'];
                    if (array_key_exists($fkColumn, $data)) {
                        $fks[$fkColumn] = $data[$fkColumn];
                    }
                }
            }
            if ($fks !== []) {
                $this->hydratedFks[$entity] = $fks;
            }
        }

        return $entity;
    }

    private function updateEntity(object $entity): int
    {
        $data = $this->extract($entity);
        $idColumn = $this->columnName($this->idProperty());
        unset($data[$idColumn]);
        // Relations may contribute only the FK column; re-add if it was
        // the sole writable value.
        if ($data === []) {
            return 0;
        }
        $sets = [];
        $params = [];
        foreach ($data as $column => $value) {
            $sets[] = $this->dialect()->quoteIdentifier($column) . ' = ?';
            $params[] = $value;
        }
        $params[] = $this->idValue($entity);

        return $this->db->execute(
            'UPDATE ' . $this->dialect()->quoteIdentifier($this->table())
            . ' SET ' . implode(', ', $sets)
            . ' WHERE ' . $this->dialect()->quoteIdentifier($idColumn) . ' = ?',
            $params,
        );
    }

    /**
     * Map entity property values to bindable column values.
     *
     * @return array<string, mixed> column => value
     */
    private function extract(object $entity, bool $includeId = false): array
    {
        $vars = get_object_vars($entity);
        $out = [];
        $idProperty = $this->idProperty();
        foreach ($this->metadata['columns'] as $property => $column) {
            if (!array_key_exists($property, $vars)) {
                continue; // uninitialized typed property: let the DB default apply
            }
            if ($property === $idProperty && !$includeId) {
                continue;
            }
            $out[(string) $column['column']] = $this->convertValue($vars[$property], $column);
        }
        // ManyToOne relations contribute their FK (object id wins over a
        // possibly stale scalar FK property). An unloaded null relation on a
        // hydrated entity must NOT overwrite the existing DB foreign key.
        $hydratedFks = $this->hydratedFks->offsetExists($entity) ? $this->hydratedFks[$entity] : null;
        $loadedRelations = $this->loadedRelations->offsetExists($entity) ? $this->loadedRelations[$entity] : [];
        foreach (($this->metadata['relations'] ?? []) as $property => $relation) {
            if (($relation['kind'] ?? null) !== 'manyToOne' || !array_key_exists($property, $vars)) {
                continue;
            }
            $fkColumn = (string) $relation['column'];
            $value = $vars[$property];
            if (is_object($value)) {
                $targetRepository = $this->orm->repositoryForName((string) $relation['target']);
                $out[$fkColumn] = $targetRepository->idValue($value);
            } elseif ($value === null && !isset($out[$fkColumn])) {
                if ($hydratedFks !== null && array_key_exists($fkColumn, $hydratedFks) && !isset($loadedRelations[$property])) {
                    $out[$fkColumn] = $hydratedFks[$fkColumn];
                } else {
                    $out[$fkColumn] = null;
                }
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $column */
    private function convertValue(mixed $value, array $column): mixed
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if ($value instanceof \DateTimeInterface) {
            // Store naive UTC datetimes, matching CreatedAt/UpdatedAt.
            $utc = $value->getTimezone()->getName() === 'UTC'
                ? $value
                : DateTimeImmutable::createFromInterface($value)->setTimezone(self::utc());

            return ($column['type'] ?? null) === 'date' ? $utc->format('Y-m-d') : $utc->format('Y-m-d H:i:s');
        }
        if (is_object($value) && (!($value instanceof \JsonSerializable) || ($column['type'] ?? null) !== 'json')) {
            // Relation object used as a criteria/insert value: use its id.
            $repository = $this->orm->repositoryForName($value::class);

            return $repository->idValue($value);
        }
        if (($column['type'] ?? null) === 'json' && (is_array($value) || $value instanceof \JsonSerializable)) {
            return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        return $value;
    }

    /**
     * @param array<string, mixed> $data
     * @return T
     */
    private function make(array $data): object
    {
        $class = $this->entityClass;
        $entity = new $class();
        $this->applyData($entity, $data);

        return $entity;
    }

    /** @param array<string, mixed> $data */
    private function applyData(object $entity, array $data): void
    {
        $columns = $this->metadata['columns'];
        $relations = $this->metadata['relations'] ?? [];
        foreach ($data as $key => $value) {
            $key = (string) $key;
            if (isset($columns[$key])) {
                $entity->{$key} = $this->castForProperty($value, $columns[$key]);
                continue;
            }
            if (isset($relations[$key])) {
                $entity->{$key} = $this->relationValue($key, $relations[$key], $value);
                $this->markRelationLoaded($entity, $key);
                continue;
            }
            foreach ($columns as $property => $column) {
                if ((string) $column['column'] === $key) {
                    $entity->{$property} = $this->castForProperty($value, $column);
                    continue 2;
                }
            }
            foreach ($relations as $property => $relation) {
                if (($relation['kind'] ?? null) === 'manyToOne' && (string) ($relation['column'] ?? '') === $key) {
                    $entity->{$property} = $this->relationValue($property, $relation, $value);
                    $this->markRelationLoaded($entity, $property);
                    continue 2;
                }
            }
            throw new OrmException('Unknown property \'' . $key . '\' for ' . $this->entityClass);
        }
    }

    /** @param array<string, mixed> $relation */
    private function relationValue(string $property, array $relation, mixed $value): mixed
    {
        if (($relation['kind'] ?? null) !== 'manyToOne') {
            if (!is_array($value)) {
                throw new OrmException('Relation ' . $this->entityClass . '::$' . $property . ' expects an array.');
            }

            return $value;
        }
        if ($value === null) {
            return null;
        }
        $target = (string) ($relation['target'] ?? '');
        if (is_object($value)) {
            if ($target !== '' && !$value instanceof $target) {
                throw new OrmException(
                    'Relation ' . $this->entityClass . '::$' . $property . ' expects ' . $target . ', got ' . $value::class,
                );
            }

            return $value;
        }
        if (!is_int($value) && !is_string($value)) {
            throw new OrmException(
                'Relation ' . $this->entityClass . '::$' . $property . ' expects a related entity or its id.',
            );
        }
        $repository = $this->orm->repositoryForName($target);
        $related = $repository->find($value);
        if ($related === null) {
            throw new OrmException(
                'Related ' . $target . ' #' . $value . ' for ' . $this->entityClass . '::$' . $property . ' does not exist.',
            );
        }

        return $related;
    }

    /** @param array<string, mixed> $column */
    private function castForProperty(mixed $value, array $column): mixed
    {
        if ($value === null || is_object($value) || is_array($value)) {
            return $value;
        }

        return $this->cast($value, $column);
    }

    private function touch(object $entity, bool $creating): void
    {
        $vars = get_object_vars($entity);
        foreach ([true, false] as $isCreatedMarker) {
            $property = $isCreatedMarker ? ($this->metadata['createdAt'] ?? null) : ($this->metadata['updatedAt'] ?? null);
            if (!is_string($property)) {
                continue;
            }
            if ($isCreatedMarker && !$creating) {
                continue;
            }
            if ($isCreatedMarker && array_key_exists($property, $vars) && $vars[$property] !== null) {
                continue; // respect an explicitly set created-at
            }
            $column = $this->metadata['columns'][$property] ?? null;
            $phpType = is_array($column) ? (string) ($column['phpType'] ?? 'string') : 'string';
            $entity->{$property} = match ($phpType) {
                'DateTimeImmutable', 'DateTimeInterface' => new DateTimeImmutable('now', self::utc()),
                'DateTime' => new DateTime('now', self::utc()),
                default => gmdate('Y-m-d H:i:s'),
            };
        }
    }

    // -------------------------------------------------------------- internal

    private function table(): string
    {
        return (string) $this->metadata['table'];
    }

    private function idProperty(): string
    {
        return (string) $this->metadata['id'];
    }

    /**
     * @internal used by sibling repositories for relation loading
     */
    public function idValue(object $entity): int|string|null
    {
        $property = $this->idProperty();
        $vars = get_object_vars($entity);
        if (!array_key_exists($property, $vars) || $vars[$property] === null || $vars[$property] === '') {
            return null;
        }
        $value = $vars[$property];
        if ($value instanceof BackedEnum) {
            $value = $value->value;
        }

        return is_int($value) ? $value : (string) $value;
    }

    /** @return array<string, mixed> */
    public function metadata(): array
    {
        return $this->metadata;
    }

    /**
     * Raw rows for relation loading by sibling repositories.
     *
     * @internal
     * @param array<string, mixed> $where
     * @return list<array<string, mixed>>
     */
    public function selectRows(array $where): array
    {
        return $this->select($where, [], null, 0);
    }

    /**
     * Hydrate an entity from a raw row (relation loading).
     *
     * @internal
     * @param array<string, mixed> $row
     */
    public function hydrateRow(array $row): object
    {
        return $this->hydrate($row);
    }
}
