<?php

declare(strict_types=1);

namespace Stride\Queue\Compiler;

use DateTimeImmutable;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionType;
use RuntimeException;
use Stride\Compiler\Generator;
use Stride\Compiler\GeneratorContext;
use Stride\Queue\Attributes\Job;
use Throwable;
use UnitEnum;

final class QueueMetadataGenerator implements Generator
{
    /** @return array<string, string> */
    public function generate(GeneratorContext $context): array
    {
        $jobs = [];
        foreach ($context->discovered as $discovered) {
            if ($discovered->kind !== 'class' || !class_exists($discovered->class)) {
                continue;
            }

            $reflection = new ReflectionClass($discovered->class);
            $attributes = $reflection->getAttributes(Job::class);
            if ($attributes === []) {
                continue;
            }
            if (count($attributes) !== 1) {
                $context->diagnostics->error(
                    'queued job has duplicate #[Job] attributes: ' . $reflection->getName(),
                    $reflection->getFileName() ?: $discovered->file,
                    $reflection->getStartLine() ?: $discovered->line,
                );

                continue;
            }

            try {
                $jobs[$reflection->getName()] = $this->jobMetadata($reflection, $attributes[0]->newInstance(), $context->serviceTypes);
            } catch (Throwable $error) {
                $context->diagnostics->error(
                    'invalid queued job ' . $reflection->getName() . ': ' . $error->getMessage(),
                    $reflection->getFileName() ?: $discovered->file,
                    $reflection->getStartLine() ?: $discovered->line,
                    'queued jobs must have a serializable constructor payload, a public void handle() method, and worker-scoped handler dependencies',
                );
            }
        }

        ksort($jobs);
        $contents = "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($jobs, true) . ";\n";

        return ['var/cache/stride/jobs.php' => $contents];
    }

    /**
     * @param array<string, string> $serviceTypes
     * @return array{queue:string,tries:int,backoff:list<int>,fields:array<string,array<string,mixed>>,handler:list<string>}
     */
    private function jobMetadata(ReflectionClass $job, Job $attribute, array $serviceTypes): array
    {
        if (!$job->isFinal() || !$job->isReadOnly() || $job->getParentClass() !== false) {
            throw new RuntimeException('job class must be final, readonly and have no parent class');
        }
        if ($job->isAbstract()) {
            throw new RuntimeException('job class must be instantiable');
        }

        $constructor = $job->getConstructor();
        if ($constructor !== null && !$constructor->isPublic()) {
            throw new RuntimeException('payload constructor must be public');
        }
        $fields = $constructor === null ? [] : $this->constructorFields($constructor, $job, [$job->getName()]);
        $fieldNames = array_fill_keys(array_keys($fields), true);
        foreach ($job->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }
            if (!$property->isPublic() || !$property->isReadOnly() || !$property->isPromoted() || !isset($fieldNames[$property->getName()])) {
                throw new RuntimeException('every instance property must be a public readonly constructor-promoted payload field');
            }
        }

        if (!$job->hasMethod('handle')) {
            throw new RuntimeException('job class must define a handle() method');
        }
        $handle = $job->getMethod('handle');
        $returnType = $handle->getReturnType();
        if (!$handle->isPublic() || $handle->isStatic() || $handle->isAbstract()
            || !$returnType instanceof ReflectionNamedType || $returnType->getName() !== 'void') {
            throw new RuntimeException('handle() must be a public, non-static method with a void return type');
        }

        $handler = [];
        foreach ($handle->getParameters() as $parameter) {
            if ($parameter->isPassedByReference() || $parameter->isVariadic()) {
                throw new RuntimeException('handle() dependencies cannot be passed by reference or variadic');
            }
            $type = $parameter->getType();
            if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
                throw new RuntimeException('handle() parameters must use a single registered service type');
            }
            $serviceType = $this->resolveTypeName($type->getName(), $job);
            if (!isset($serviceTypes[$serviceType])) {
                throw new RuntimeException('handle() dependency is not worker-scoped or registered: ' . $serviceType);
            }
            $handler[] = $serviceType;
        }

        return [
            'queue' => $attribute->queue,
            'tries' => $attribute->tries,
            'backoff' => $attribute->backoff,
            'fields' => $fields,
            'handler' => $handler,
        ];
    }

    /**
     * @param list<class-string> $stack
     * @return array<string, array<string, mixed>>
     */
    private function constructorFields(\ReflectionMethod $constructor, ReflectionClass $class, array $stack): array
    {
        $fields = [];
        foreach ($constructor->getParameters() as $parameter) {
            if ($parameter->isVariadic() || $parameter->isPassedByReference() || $parameter->isDefaultValueAvailable()) {
                throw new RuntimeException('payload constructor parameters must be required, non-variadic and passed by value');
            }
            $property = $class->getProperty($parameter->getName());
            if (!$property->isPublic() || !$property->isReadOnly() || !$property->isPromoted()) {
                throw new RuntimeException('payload constructor parameters must promote public readonly properties');
            }
            $fields[$parameter->getName()] = $this->describeType($parameter->getType(), $class, $stack);
        }

        return $fields;
    }

    /**
     * @param list<class-string> $stack
     * @return array<string, mixed>
     */
    private function describeType(?ReflectionType $type, ReflectionClass $context, array $stack): array
    {
        if (!$type instanceof ReflectionNamedType) {
            throw new RuntimeException('payload fields must have one named type; unions, intersections and untyped values are unsupported');
        }
        $name = $this->resolveTypeName($type->getName(), $context);
        if ($type->isBuiltin()) {
            $kind = match ($name) {
                'int', 'float', 'string', 'bool', 'array' => $name === 'array' ? 'json' : $name,
                default => throw new RuntimeException('unsupported payload type: ' . $name),
            };
            $descriptor = ['kind' => $kind];
        } elseif ($name === DateTimeImmutable::class) {
            $descriptor = ['kind' => 'datetime'];
        } elseif ($name === \Closure::class) {
            throw new RuntimeException('closures cannot be serialized as job payloads');
        } elseif (enum_exists($name)) {
            $enum = new \ReflectionEnum($name);
            if (!$enum->isBacked()) {
                throw new RuntimeException('only backed enums can be payload fields: ' . $name);
            }
            $backingType = $enum->getBackingType();
            if (!$backingType instanceof ReflectionNamedType) {
                throw new RuntimeException('backed enum has no supported backing type: ' . $name);
            }
            $descriptor = ['kind' => 'enum', 'class' => $name, 'backing' => $backingType->getName()];
        } elseif (class_exists($name)) {
            $descriptor = $this->describeDto($name, $stack);
        } else {
            throw new RuntimeException('unsupported payload class type: ' . $name);
        }

        return $type->allowsNull() ? ['kind' => 'nullable', 'inner' => $descriptor] : $descriptor;
    }

    /**
     * @param list<class-string> $stack
     * @return array<string, mixed>
     */
    private function describeDto(string $name, array $stack): array
    {
        if (in_array($name, $stack, true)) {
            throw new RuntimeException('recursive payload DTOs are unsupported: ' . $name);
        }
        if ($name === DateTimeImmutable::class || is_a($name, UnitEnum::class, true)) {
            throw new RuntimeException('unsupported payload class type: ' . $name);
        }

        $dto = new ReflectionClass($name);
        if (!$dto->isFinal() || !$dto->isReadOnly() || $dto->getParentClass() !== false) {
            throw new RuntimeException('nested payload DTOs must be final, readonly and have no parent class: ' . $name);
        }
        $constructor = $dto->getConstructor();
        if ($constructor !== null && !$constructor->isPublic()) {
            throw new RuntimeException('nested payload DTO constructor must be public: ' . $name);
        }
        $nextStack = [...$stack, $name];
        $fields = $constructor === null ? [] : $this->constructorFields($constructor, $dto, $nextStack);
        $fieldNames = array_fill_keys(array_keys($fields), true);
        foreach ($dto->getProperties() as $property) {
            if (!$property->isStatic()
                && (!$property->isPublic() || !$property->isReadOnly() || !$property->isPromoted() || !isset($fieldNames[$property->getName()]))) {
                throw new RuntimeException('every nested DTO property must be a public readonly constructor-promoted field: ' . $name);
            }
        }

        return ['kind' => 'dto', 'class' => $name, 'fields' => $fields];
    }

    private function resolveTypeName(string $name, ReflectionClass $context): string
    {
        if ($name === 'self' || $name === 'static') {
            return $context->getName();
        }
        if ($name === 'parent') {
            $parent = $context->getParentClass();
            if ($parent === false) {
                throw new RuntimeException('parent payload types require a parent class');
            }

            return $parent->getName();
        }

        return ltrim($name, '\\');
    }
}
