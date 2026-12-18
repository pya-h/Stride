<?php

declare(strict_types=1);

namespace Stride\Orm;

use BackedEnum;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionUnionType;
use Stride\Orm\Attributes\Column;
use Stride\Orm\Attributes\CreatedAt;
use Stride\Orm\Attributes\Entity;
use Stride\Orm\Attributes\Id;
use Stride\Orm\Attributes\ManyToOne;
use Stride\Orm\Attributes\OneToMany;
use Stride\Orm\Attributes\UpdatedAt;

/**
 * Builds entity metadata from attribute classes. Runs at code-generation
 * time (stride build / orm:generate) and, for the runtime Orm fallback,
 * once per process — never per row. The result is a plain array so a
 * generated client can embed it without any runtime reflection.
 *
 * Metadata shape:
 * array{
 *   entity: class-string, table: string, id: string (property name),
 *   idGenerated: bool, createdAt: ?string, updatedAt: ?string,
 *   columns: array<string, array{property:string,column:string,type:string,phpType:string,enumBacking:?string,nullable:bool,unique:bool,hasDefault:bool,default:mixed,length:?int,precision:?int,scale:?int}>,
 *   relations: array<string, array{kind:string,target:class-string,column:?string,mappedBy:?string,nullable:bool}>
 * }
 */
final class MetadataFactory
{
    /** @var array<string, array<string, mixed>> */
    private static array $cache = [];

    /** @return array<string, mixed> */
    public static function fromClass(string $entityClass): array
    {
        if (isset(self::$cache[$entityClass])) {
            return self::$cache[$entityClass];
        }

        return self::$cache[$entityClass] = self::build($entityClass);
    }

    public static function snake(string $name): string
    {
        $snake = preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', $name) ?? $name;

        return strtolower($snake);
    }

    public static function pluralize(string $snakeSingular): string
    {
        if (preg_match('/[^aeiou]y$/', $snakeSingular) === 1) {
            return substr($snakeSingular, 0, -1) . 'ies';
        }
        if (preg_match('/(s|x|z|ch|sh)$/', $snakeSingular) === 1) {
            return $snakeSingular . 'es';
        }

        return $snakeSingular . 's';
    }

    public static function defaultTable(string $entityClass): string
    {
        $position = strrpos($entityClass, '\\');
        $short = $position === false ? $entityClass : substr($entityClass, $position + 1);

        return self::pluralize(self::snake($short));
    }

    /** @return array<string, mixed> */
    private static function build(string $entityClass): array
    {
        if (!class_exists($entityClass)) {
            throw new OrmException('Entity class does not exist: ' . $entityClass);
        }
        $reflection = new ReflectionClass($entityClass);
        $entityAttribute = self::attribute($reflection, Entity::class);
        if (!$entityAttribute instanceof Entity) {
            throw new OrmException('Entity class is missing #[Entity]: ' . $entityClass);
        }

        $table = $entityAttribute->table ?? self::defaultTable($entityClass);
        self::assertIdentifier($table, 'table', $entityClass);

        $columns = [];
        $relations = [];
        $columnNames = [];
        $idProperty = null;
        $idGenerated = true;
        $createdAt = null;
        $updatedAt = null;

        foreach ($reflection->getProperties() as $property) {
            $name = $property->getName();
            $id = self::attribute($property, Id::class);
            $column = self::attribute($property, Column::class);
            $manyToOne = self::attribute($property, ManyToOne::class);
            $oneToMany = self::attribute($property, OneToMany::class);
            $isCreatedAt = self::attribute($property, CreatedAt::class) instanceof CreatedAt;
            $isUpdatedAt = self::attribute($property, UpdatedAt::class) instanceof UpdatedAt;

            if ($id === null && $column === null && $manyToOne === null && $oneToMany === null && !$isCreatedAt && !$isUpdatedAt) {
                continue; // plain object property, not mapped
            }
            if (!$property->isPublic()) {
                throw new OrmException('Mapped entity properties must be public: ' . $entityClass . '::$' . $name);
            }
            if ($property->isStatic()) {
                throw new OrmException('Mapped entity properties cannot be static: ' . $entityClass . '::$' . $name);
            }

            [$phpType, $nullable] = self::propertyType($property, $entityClass);
            if ($column instanceof Column && $column->nullable) {
                $nullable = true;
            }

            if ($column instanceof Column && ($manyToOne instanceof ManyToOne || $oneToMany instanceof OneToMany)) {
                throw new OrmException('Mapped property ' . $name . ' cannot carry both #[Column] and a relation attribute');
            }
            if ($oneToMany instanceof OneToMany) {
                $relations[$name] = [
                    'kind' => 'oneToMany',
                    'target' => $oneToMany->target,
                    'column' => null,
                    'mappedBy' => $oneToMany->mappedBy,
                    'nullable' => false,
                ];
                continue;
            }
            if ($manyToOne instanceof ManyToOne) {
                $fkColumn = $manyToOne->column ?? self::snake($name) . '_id';
                self::assertIdentifier($fkColumn, 'column', $entityClass);
                $relations[$name] = [
                    'kind' => 'manyToOne',
                    'target' => $manyToOne->target,
                    'column' => $fkColumn,
                    'mappedBy' => null,
                    'nullable' => $manyToOne->nullable || $nullable,
                ];
                // The relation property is not a scalar column: the foreign
                // key is synthetic (or declared separately with #[Column]).
                continue;
            }

            if ($isCreatedAt) {
                $createdAt = $name;
            }
            if ($isUpdatedAt) {
                $updatedAt = $name;
            }

            $enumBacking = null;
            if (enum_exists($phpType) && is_subclass_of($phpType, BackedEnum::class)) {
                $backing = (new \ReflectionEnum($phpType))->getBackingType();
                $enumBacking = $backing !== null && $backing->getName() === 'int' ? 'int' : 'string';
            }

            $type = $column instanceof Column && $column->type !== null
                ? $column->type
                : (($isCreatedAt || $isUpdatedAt)
                    ? 'datetime'
                    : ($enumBacking !== null
                        ? ($enumBacking === 'int' ? 'integer' : 'string')
                        : self::logicalType($phpType, $entityClass, $name)));
            $columnName = $column instanceof Column && $column->name !== null
                ? $column->name
                : self::snake($name);
            self::assertIdentifier($columnName, 'column', $entityClass);
            if (isset($columnNames[$columnName])) {
                throw new OrmException('Duplicate column ' . $columnName . ' in entity ' . $entityClass);
            }
            $columnNames[$columnName] = true;

            $hasDefault = false;
            $default = null;
            if ($column instanceof Column) {
                $hasDefault = $column->hasDefault || $column->default !== null;
                $default = $column->default;
                if ($hasDefault && !is_scalar($default) && $default !== null) {
                    throw new OrmException('Column defaults must be scalar or null: ' . $entityClass . '::$' . $name);
                }
            }

            $columns[$name] = [
                'property' => $name,
                'column' => $columnName,
                'type' => $type,
                'phpType' => $phpType,
                'enumBacking' => $enumBacking,
                'nullable' => $nullable,
                'unique' => $column instanceof Column && $column->unique,
                'hasDefault' => $hasDefault,
                'default' => $default,
                'length' => $column instanceof Column ? $column->length : null,
                'precision' => $column instanceof Column ? $column->precision : null,
                'scale' => $column instanceof Column ? $column->scale : null,
            ];

            if ($id instanceof Id) {
                if ($idProperty !== null) {
                    throw new OrmException('Entity has more than one #[Id]: ' . $entityClass);
                }
                $idProperty = $name;
                $idGenerated = $id->generated;
            }
        }

        if ($idProperty === null) {
            throw new OrmException('Entity needs an #[Id] property: ' . $entityClass);
        }

        // Synthetic foreign-key columns must not collide with scalar
        // column names or with each other.
        $relationColumns = [];
        foreach ($relations as $relation) {
            if ($relation['kind'] === 'manyToOne' && is_string($relation['column'])) {
                if (isset($columnNames[$relation['column']]) || isset($relationColumns[$relation['column']])) {
                    throw new OrmException('Duplicate column ' . $relation['column'] . ' in entity ' . $entityClass);
                }

                $relationColumns[$relation['column']] = true;
            }
        }

        return [
            'entity' => $entityClass,
            'table' => $table,
            'id' => $idProperty,
            'idGenerated' => $idGenerated,
            'createdAt' => $createdAt,
            'updatedAt' => $updatedAt,
            'columns' => $columns,
            'relations' => $relations,
        ];
    }

    /** @return array{0: string, 1: bool} php type name, nullable */
    private static function propertyType(ReflectionProperty $property, string $entityClass): array
    {
        $type = $property->getType();
        if ($type instanceof ReflectionNamedType) {
            return [$type->getName(), $type->allowsNull()];
        }
        if ($type instanceof ReflectionUnionType) {
            $names = [];
            $nullable = false;
            foreach ($type->getTypes() as $part) {
                if ($part instanceof ReflectionNamedType && $part->getName() === 'null') {
                    $nullable = true;
                    continue;
                }
                if (!$part instanceof ReflectionNamedType) {
                    throw new OrmException('Unsupported property type on ' . $entityClass . '::$' . $property->getName());
                }
                $names[] = $part->getName();
            }
            if (count($names) === 1) {
                return [$names[0], $nullable];
            }
            throw new OrmException('Union types (other than ?T) are not supported on mapped properties: ' . $entityClass . '::$' . $property->getName());
        }

        throw new OrmException('Mapped properties need a simple type declaration: ' . $entityClass . '::$' . $property->getName());
    }

    private static function logicalType(string $phpType, string $entityClass, string $propertyName): string
    {
        return match ($phpType) {
            'int' => 'integer',
            'float' => 'float',
            'bool' => 'boolean',
            'string' => 'string',
            'array' => 'json',
            'DateTimeImmutable', 'DateTime' => 'datetime',
            default => self::logicalTypeForClass($phpType, $entityClass, $propertyName),
        };
    }

    private static function logicalTypeForClass(string $phpType, string $entityClass, string $propertyName): string
    {
        if (enum_exists($phpType) && is_subclass_of($phpType, BackedEnum::class)) {
            $backing = (new \ReflectionEnum($phpType))->getBackingType();

            return $backing !== null && $backing->getName() === 'int' ? 'integer' : 'string';
        }
        if ($phpType === 'DateTimeInterface') {
            return 'datetime';
        }

        throw new OrmException(
            'Cannot derive a column type for ' . $entityClass . '::$' . $propertyName . ' of type ' . $phpType
            . '; declare the property with a builtin/enum/datetime type or set #[Column(type: ...)]',
        );
    }

    private static function assertIdentifier(string $name, string $what, string $entityClass): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
            throw new OrmException("Invalid {$what} name '{$name}' in entity {$entityClass}");
        }
    }

    /** @param ReflectionClass<object>|ReflectionProperty $target */
    private static function attribute(ReflectionClass|ReflectionProperty $target, string $attributeClass): ?object
    {
        foreach ($target->getAttributes($attributeClass) as $attribute) {
            return $attribute->newInstance();
        }

        return null;
    }
}
