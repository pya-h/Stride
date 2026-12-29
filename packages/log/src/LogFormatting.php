<?php

declare(strict_types=1);

namespace Stride\Log;

use Psr\Log\LogLevel;

/**
 * Shared PSR-3 message handling: context interpolation and level checks.
 * Loggers must never throw for bad message/context data (invalid levels are
 * the one exception PSR-3 requires to be reported).
 */
trait LogFormatting
{
    /**
     * @param array<string, mixed> $context
     */
    private static function interpolate(string $message, array $context): string
    {
        if ($context === [] || !str_contains($message, '{')) {
            return $message;
        }

        $replacements = [];
        foreach ($context as $key => $value) {
            $rendered = self::renderContextValue($value);
            if ($rendered !== null) {
                $replacements['{' . $key . '}'] = $rendered;
            }
        }

        return strtr($message, $replacements);
    }

    private static function assertValidLevel(mixed $level): string
    {
        if (is_string($level)) {
            $normalized = $level;
        } elseif ($level instanceof \Stringable) {
            try {
                $normalized = (string) $level;
            } catch (\Throwable) {
                throw new \InvalidArgumentException('Invalid log level: __toString() failed.');
            }
        } else {
            throw new \InvalidArgumentException('Invalid log level: ' . get_debug_type($level));
        }
        $valid = [
            LogLevel::EMERGENCY, LogLevel::ALERT, LogLevel::CRITICAL, LogLevel::ERROR,
            LogLevel::WARNING, LogLevel::NOTICE, LogLevel::INFO, LogLevel::DEBUG,
        ];
        if (!in_array($normalized, $valid, true)) {
            throw new \InvalidArgumentException("Invalid log level: {$normalized}");
        }

        return $normalized;
    }

    private static function stringifyMessage(string|\Stringable $message): string
    {
        if (is_string($message)) {
            return $message;
        }
        try {
            return (string) $message;
        } catch (\Throwable) {
            return '[unstringable ' . $message::class . ']';
        }
    }

    private static function renderContextValue(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === null) {
            return '';
        }
        if ($value instanceof \Stringable) {
            try {
                return (string) $value;
            } catch (\Throwable) {
                return null;
            }
        }
        if (is_array($value)) {
            $encoded = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

            return is_string($encoded) ? $encoded : null;
        }

        return null;
    }

    /**
     * Make arbitrary context safe for JSON encoding (loggers must not throw).
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private static function sanitizeContext(array $context): array
    {
        $out = [];
        foreach ($context as $key => $value) {
            $out[$key] = self::sanitizeValue($value, 0);
        }

        return $out;
    }

    /** Max nesting depth before a context value is truncated. */
    private const SANITIZE_MAX_DEPTH = 64;

    private static function sanitizeValue(mixed $value, int $depth = 0): mixed
    {
        if ($depth > self::SANITIZE_MAX_DEPTH) {
            return ['__truncated' => true];
        }
        if ($value instanceof \Throwable) {
            return [
                '__exception' => $value::class,
                'message' => $value->getMessage(),
                'code' => $value->getCode(),
            ];
        }
        if (is_resource($value)) {
            return '[resource]';
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = self::sanitizeValue($item, $depth + 1);
            }

            return $out;
        }
        if (is_object($value)) {
            if ($value instanceof \Stringable) {
                try {
                    return (string) $value;
                } catch (\Throwable) {
                    return ['__class' => $value::class, '__error' => '__toString() failed'];
                }
            }
            if ($value instanceof \JsonSerializable) {
                try {
                    $data = $value->jsonSerialize();

                    return is_array($data) ? self::sanitizeValue($data, $depth + 1) : $data;
                } catch (\Throwable) {
                    return ['__class' => $value::class, '__jsonSerialize' => 'failed'];
                }
            }
            if ($value instanceof \DateTimeInterface) {
                try {
                    return ['__class' => $value::class, 'date' => $value->format(DATE_ATOM)];
                } catch (\Throwable) {
                    return ['__class' => $value::class, '__date' => 'failed'];
                }
            }

            // Read all properties (private/protected included) by binding
            // the extraction closure to every class in the hierarchy.
            $properties = [];
            try {
                $objectVars = [];
                $scopes = [get_class($value)];
                foreach (class_parents($value) ?: [] as $parent) {
                    $scopes[] = $parent;
                }
                foreach ($scopes as $scope) {
                    $extract = @\Closure::bind(
                        function (object $object): array {
                            return get_object_vars($object);
                        },
                        null,
                        $scope,
                    );
                    if ($extract instanceof \Closure) {
                        foreach ($extract($value) as $propertyName => $propertyValue) {
                            $objectVars[$propertyName] = $propertyValue;
                        }
                    }
                }
                foreach ($objectVars as $propertyName => $propertyValue) {
                    $properties[$propertyName] = self::sanitizeValue($propertyValue, $depth + 1);
                }
            } catch (\Throwable) {
                // Some objects cannot be bound; log what is visible.
            }
            return ['__class' => $value::class, 'properties' => $properties];
        }
        if (is_float($value) && !is_finite($value)) {
            return (string) $value;
        }

        return $value;
    }

    /**
     * Escape line breaks so user-controlled text cannot forge log records.
     */
    private static function escapeNewlines(string $text): string
    {
        return str_replace(["\r", "\n"], ['\r', '\n'], $text);
    }
}
