<?php

declare(strict_types=1);

namespace Stride\Orm;

use Stride\Db\Database;

/**
 * Runtime ORM client over a Stride Database.
 *
 * Two construction modes:
 *  - runtime: `new Orm($db, [User::class, Post::class])` — metadata is read
 *    from the entity attributes once per process.
 *  - generated: a compiled client (stride build / orm:generate) passes
 *    embedded metadata, so requests do no reflection at all.
 *
 * Access is Prisma-flavoured: `$orm->users->findMany(...)` resolves the
 * `users` table to its repository, as does `$orm->repository(User::class)`.
 */
class Orm
{
    /** @var array<string, array<string, mixed>> */
    private array $metadataByEntity = [];

    /** @var array<string, string> table or accessor name => entity class */
    private array $entityByAccessor = [];

    /** @var array<string, string> table name => entity class */
    private array $entityByTable = [];

    /** @var array<class-string, Repository<object>> */
    private array $repositories = [];

    /**
     * @param list<class-string> $entities
     * @param list<array<string, mixed>>|null $metadata embedded entity metadata (generated client)
     */
    public function __construct(
        private readonly Database $db,
        array $entities = [],
        ?array $metadata = null,
    ) {
        if ($metadata !== null) {
            foreach ($metadata as $entry) {
                $entity = $entry['entity'] ?? null;
                if (!is_string($entity)) {
                    throw new OrmException('Generated ORM metadata is malformed (missing entity).');
                }
                $this->register($entry);
            }
        }
        foreach ($entities as $entityClass) {
            $this->register(MetadataFactory::fromClass($entityClass));
        }
        $this->validateRelations();
    }

    /**
     * Convenience factory reading entity classes from config
     * (`orm.entities` or `database.entities`).
     */
    public static function fromConfig(Database $db, \Stride\Config\Config $config): self
    {
        $entities = $config->get('orm.entities') ?? $config->get('database.entities') ?? [];
        if (!is_array($entities)) {
            throw new OrmException('Config orm.entities must be a list of entity class names.');
        }
        $classes = [];
        foreach ($entities as $entity) {
            if (!is_string($entity) || !class_exists($entity)) {
                throw new OrmException('Config orm.entities must list loadable entity classes.');
            }
            $classes[] = $entity;
        }

        return new self($db, $classes);
    }

    public function database(): Database
    {
        return $this->db;
    }

    /**
     * @template T of object
     * @param  class-string<T> $entityClass
     * @return Repository<T>
     */
    public function repository(string $entityClass): Repository
    {
        if (!isset($this->metadataByEntity[$entityClass])) {
            throw new OrmException('Entity is not registered with this Orm: ' . $entityClass);
        }
        /** @var Repository<T> $repository */
        $repository = $this->repositories[$entityClass] ?? new Repository(
            $this,
            $this->metadataByEntity[$entityClass],
            $entityClass,
        );
        $this->repositories[$entityClass] = $repository;

        return $repository;
    }

    /**
     * Repository lookup by (unverified) class name, for ORM internals such
     * as relation loading. Prefer repository() in application code.
     *
     * @internal
     * @return Repository<object>
     */
    public function repositoryForName(string $entityClass): Repository
    {
        if (!class_exists($entityClass)) {
            throw new OrmException('Entity class does not exist: ' . $entityClass);
        }

        return $this->repository($entityClass);
    }

    /**
     * Prisma-style table accessor: $orm->users, $orm->user (singular).
     *
     * @return Repository<object>
     */
    public function __get(string $name): Repository
    {
        $entity = $this->entityByAccessor[$name] ?? null;
        if ($entity === null) {
            throw new OrmException(
                'Unknown ORM accessor \'' . $name . '\'. Known accessors: '
                . implode(', ', array_keys($this->entityByAccessor)),
            );
        }

        return $this->repositoryForName($entity);
    }

    /**
     * @template T
     * @param callable(self): T $work
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        return $this->db->transaction(fn (Database $db): mixed => $work($this));
    }

    /** @return array<string, mixed>|null */
    public function metadataFor(string $entityClass): ?array
    {
        return $this->metadataByEntity[$entityClass] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function allMetadata(): array
    {
        return $this->metadataByEntity;
    }

    /** @param array<string, mixed> $metadata */
    private function register(array $metadata): void
    {
        $entity = (string) ($metadata['entity'] ?? '');
        $table = (string) ($metadata['table'] ?? '');
        if ($entity === '' || $table === '') {
            throw new OrmException('Malformed entity metadata for ' . $entity);
        }
        if (isset($this->metadataByEntity[$entity])) {
            return;
        }
        $existing = $this->entityByTable[$table] ?? null;
        if ($existing !== null && $existing !== $entity) {
            throw new OrmException("Table '{$table}' is mapped by both {$existing} and {$entity}.");
        }
        $this->metadataByEntity[$entity] = $metadata;
        $this->entityByTable[$table] = $entity;
        $this->entityByAccessor[$table] = $entity;
        $position = strrpos($entity, '\\');
        $short = $position === false ? $entity : substr($entity, $position + 1);
        $singular = MetadataFactory::snake($short);
        $this->entityByAccessor[$singular] ??= $entity;
    }

    private function validateRelations(): void
    {
        foreach ($this->metadataByEntity as $entity => $metadata) {
            foreach (($metadata['relations'] ?? []) as $property => $relation) {
                $target = (string) ($relation['target'] ?? '');
                $targetMetadata = $this->metadataByEntity[$target] ?? null;
                if ($targetMetadata === null) {
                    throw new OrmException(
                        "Relation {$entity}::\${$property} targets {$target}, which is not registered with this Orm;"
                        . ' register every entity (orm.entities or the generated client).',
                    );
                }
                if (($relation['kind'] ?? null) === 'oneToMany') {
                    $mappedBy = (string) ($relation['mappedBy'] ?? '');
                    $inverse = ($targetMetadata['relations'] ?? [])[$mappedBy] ?? null;
                    if (!is_array($inverse)
                        || ($inverse['kind'] ?? null) !== 'manyToOne'
                        || ($inverse['target'] ?? null) !== $entity) {
                        throw new OrmException(
                            "OneToMany {$entity}::\${$property} mappedBy '{$mappedBy}' must name a ManyToOne on {$target} pointing back to {$entity}.",
                        );
                    }
                }
            }
        }
    }
}
