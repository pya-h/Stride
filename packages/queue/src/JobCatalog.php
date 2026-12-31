<?php

declare(strict_types=1);

namespace Stride\Queue;

use BackedEnum;
use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use RuntimeException;

final readonly class JobCatalog
{
    private const MAX_JSON_ARRAY_DEPTH = 64;

    /**
     * @param array<string, array{queue:string,tries:int,backoff:list<int>,fields:array<string,array<string,mixed>>,handler:list<string>}> $jobs
     */
    public function __construct(private array $jobs)
    {
        foreach ($jobs as $class => $job) {
            if (!is_string($class) || !is_array($job)
                || !is_string($job['queue'] ?? null)
                || !is_int($job['tries'] ?? null)
                || !is_array($job['backoff'] ?? null)
                || !is_array($job['fields'] ?? null)
                || !is_array($job['handler'] ?? null)) {
                throw new RuntimeException('Compiled queue metadata has an invalid job entry.');
            }
        }
    }

    public static function fromFile(string $file): self
    {
        if (!is_file($file)) {
            throw new RuntimeException('Compiled queue metadata is missing: ' . $file . '; run stride build.');
        }
        $jobs = require $file;
        if (!is_array($jobs)) {
            throw new RuntimeException('Compiled queue metadata must return a job map: ' . $file);
        }

        return new self($jobs);
    }

    /**
     * @return array{job:class-string,queue:string,tries:int,backoff:list<int>,payload:string}
     */
    public function encode(object $job): array
    {
        $class = $job::class;
        $definition = $this->jobs[$class] ?? null;
        if ($definition === null) {
            throw new QueuePayloadException('Job is not registered in the compiled queue catalog: ' . $class);
        }

        $values = get_object_vars($job);
        $payload = $this->encodeFields($values, $definition['fields'], $class);
        try {
            $encoded = json_encode((object) $payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException $error) {
            throw new QueuePayloadException('Job payload is not valid JSON: ' . $error->getMessage(), 0, $error);
        }

        return [
            'job' => $class,
            'queue' => $definition['queue'],
            'tries' => $definition['tries'],
            'backoff' => $definition['backoff'],
            'payload' => $encoded,
        ];
    }

    public function decode(string $class, string $payload): object
    {
        $definition = $this->jobs[$class] ?? null;
        if ($definition === null) {
            throw new QueuePayloadException('Job is not registered in the compiled queue catalog: ' . $class);
        }

        try {
            $values = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $error) {
            throw new QueuePayloadException('Job payload is not valid JSON: ' . $error->getMessage(), 0, $error);
        }
        if (!is_array($values) || !str_starts_with(ltrim($payload), '{')) {
            throw new QueuePayloadException('Job payload must be a JSON object.');
        }

        $arguments = $this->decodeFields($values, $definition['fields'], $class);
        if (!class_exists($class)) {
            throw new QueuePayloadException('Job class is no longer available: ' . $class);
        }

        return new $class(...$arguments);
    }

    /** @return array{queue:string,tries:int,backoff:list<int>,handler:list<string>}|null */
    public function definition(string $class): ?array
    {
        $job = $this->jobs[$class] ?? null;
        if ($job === null) {
            return null;
        }

        return [
            'queue' => $job['queue'],
            'tries' => $job['tries'],
            'backoff' => $job['backoff'],
            'handler' => $job['handler'],
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, array<string, mixed>> $fields
     * @return array<string, mixed>
     */
    private function encodeFields(array $values, array $fields, string $path): array
    {
        self::assertSameKeys($values, $fields, $path);
        $encoded = [];
        foreach ($fields as $name => $type) {
            $encoded[$name] = $this->encodeValue($values[$name], $type, $path . '.' . $name);
        }

        return $encoded;
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, array<string, mixed>> $fields
     * @return array<string, mixed>
     */
    private function decodeFields(array $values, array $fields, string $path): array
    {
        self::assertSameKeys($values, $fields, $path);
        $decoded = [];
        foreach ($fields as $name => $type) {
            $decoded[$name] = $this->decodeValue($values[$name], $type, $path . '.' . $name);
        }

        return $decoded;
    }

    /** @param array<string, mixed> $type */
    private function encodeValue(mixed $value, array $type, string $path): mixed
    {
        $kind = $type['kind'] ?? null;
        if ($kind === 'nullable') {
            if ($value === null) {
                return null;
            }
            $inner = $type['inner'] ?? null;
            if (!is_array($inner)) {
                throw new QueuePayloadException('Invalid compiled nullable payload type at ' . $path);
            }

            return $this->encodeValue($value, $inner, $path);
        }
        if ($value === null) {
            throw new QueuePayloadException('Unexpected null at ' . $path);
        }

        return match ($kind) {
            'int' => is_int($value) ? $value : throw self::typeError($path, 'int'),
            'float' => is_float($value) ? $value : throw self::typeError($path, 'float'),
            'string' => is_string($value) ? $value : throw self::typeError($path, 'string'),
            'bool' => is_bool($value) ? $value : throw self::typeError($path, 'bool'),
            'json' => is_array($value) ? self::assertJsonValue($value, $path) : throw self::typeError($path, 'array'),
            'enum' => self::encodeEnum($value, $type, $path),
            'datetime' => self::encodeDateTime($value, $path),
            'dto' => $this->encodeDto($value, $type, $path),
            default => throw new QueuePayloadException('Unknown compiled payload type at ' . $path),
        };
    }

    /** @param array<string, mixed> $type */
    private function decodeValue(mixed $value, array $type, string $path): mixed
    {
        $kind = $type['kind'] ?? null;
        if ($kind === 'nullable') {
            if ($value === null) {
                return null;
            }
            $inner = $type['inner'] ?? null;
            if (!is_array($inner)) {
                throw new QueuePayloadException('Invalid compiled nullable payload type at ' . $path);
            }

            return $this->decodeValue($value, $inner, $path);
        }
        if ($value === null) {
            throw new QueuePayloadException('Unexpected null at ' . $path);
        }

        return match ($kind) {
            'int' => is_int($value) ? $value : throw self::typeError($path, 'int'),
            'float' => is_float($value) || is_int($value) ? (float) $value : throw self::typeError($path, 'float'),
            'string' => is_string($value) ? $value : throw self::typeError($path, 'string'),
            'bool' => is_bool($value) ? $value : throw self::typeError($path, 'bool'),
            'json' => is_array($value) ? self::assertJsonValue($value, $path) : throw self::typeError($path, 'array'),
            'enum' => self::decodeEnum($value, $type, $path),
            'datetime' => self::decodeDateTime($value, $path),
            'dto' => $this->decodeDto($value, $type, $path),
            default => throw new QueuePayloadException('Unknown compiled payload type at ' . $path),
        };
    }

    /** @param array<string, mixed> $type */
    private function encodeDto(mixed $value, array $type, string $path): object
    {
        $class = $type['class'] ?? null;
        $fields = $type['fields'] ?? null;
        if (!is_string($class) || !$value instanceof $class || !is_array($fields)) {
            throw self::typeError($path, is_string($class) ? $class : 'object');
        }

        return (object) $this->encodeFields(get_object_vars($value), $fields, $path);
    }

    /** @param array<string, mixed> $type */
    private function decodeDto(mixed $value, array $type, string $path): object
    {
        $class = $type['class'] ?? null;
        $fields = $type['fields'] ?? null;
        if (!is_string($class) || !is_array($value) || !is_array($fields) || !class_exists($class)) {
            throw new QueuePayloadException('Invalid DTO payload at ' . $path);
        }

        $arguments = $this->decodeFields($value, $fields, $path);
        return new $class(...$arguments);
    }

    /** @param array<string, mixed> $type */
    private static function encodeEnum(mixed $value, array $type, string $path): int|string
    {
        $class = $type['class'] ?? null;
        if (!is_string($class) || !$value instanceof $class || !$value instanceof BackedEnum) {
            throw self::typeError($path, is_string($class) ? $class : 'backed enum');
        }

        return $value->value;
    }

    /** @param array<string, mixed> $type */
    private static function decodeEnum(mixed $value, array $type, string $path): BackedEnum
    {
        $class = $type['class'] ?? null;
        $backing = $type['backing'] ?? null;
        if (!is_string($class) || !is_subclass_of($class, BackedEnum::class)
            || ($backing === 'int' && !is_int($value))
            || ($backing === 'string' && !is_string($value))
            || !in_array($backing, ['int', 'string'], true)) {
            throw new QueuePayloadException('Invalid enum payload at ' . $path);
        }

        $case = $class::tryFrom($value);
        if (!$case instanceof BackedEnum) {
            throw new QueuePayloadException('Unknown enum value at ' . $path);
        }

        return $case;
    }

    private static function encodeDateTime(mixed $value, string $path): array
    {
        if (!$value instanceof DateTimeImmutable) {
            throw self::typeError($path, DateTimeImmutable::class);
        }

        return [
            '__stride_datetime' => 1,
            'value' => $value->format('Y-m-d\TH:i:s.uP'),
            'timezone' => $value->getTimezone()->getName(),
        ];
    }

    private static function decodeDateTime(mixed $value, string $path): DateTimeImmutable
    {
        if (!is_array($value)
            || ($value['__stride_datetime'] ?? null) !== 1
            || !is_string($value['value'] ?? null)
            || !is_string($value['timezone'] ?? null)
            || count($value) !== 3) {
            throw new QueuePayloadException('Invalid datetime payload at ' . $path);
        }

        try {
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP', $value['value']);
            $errors = DateTimeImmutable::getLastErrors();
            if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
                throw new QueuePayloadException('Invalid datetime value at ' . $path . ': ' . $value['value']);
            }

            return $parsed->setTimezone(new DateTimeZone($value['timezone']));
        } catch (QueuePayloadException $error) {
            throw $error;
        } catch (\Exception $error) {
            throw new QueuePayloadException('Invalid datetime value at ' . $path . ': ' . $error->getMessage(), 0, $error);
        }
    }

    private static function assertJsonValue(mixed $value, string $path, int $depth = 0): mixed
    {
        if ($depth > self::MAX_JSON_ARRAY_DEPTH) {
            throw new QueuePayloadException('JSON payload exceeds the maximum array depth of ' . self::MAX_JSON_ARRAY_DEPTH . ' at ' . $path);
        }
        if (is_float($value) && !is_finite($value)) {
            throw new QueuePayloadException('Non-finite number in JSON payload at ' . $path);
        }
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                self::assertJsonValue($item, $path . '[' . (string) $key . ']', $depth + 1);
            }

            return $value;
        }
        if (is_string($value) || is_int($value) || is_float($value) || is_bool($value) || $value === null) {
            return $value;
        }

        throw new QueuePayloadException('Unserialisable value at ' . $path . ': ' . get_debug_type($value));
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, mixed> $fields
     */
    private static function assertSameKeys(array $values, array $fields, string $path): void
    {
        if (count($values) !== count($fields) || array_diff_key($values, $fields) !== []) {
            throw new QueuePayloadException('Payload fields do not match the compiled contract at ' . $path);
        }
    }

    private static function typeError(string $path, string $expected): QueuePayloadException
    {
        return new QueuePayloadException('Invalid payload type at ' . $path . '; expected ' . $expected . '.');
    }
}
