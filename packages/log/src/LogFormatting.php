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
        $level = (string) $level;
        $valid = [
            LogLevel::EMERGENCY, LogLevel::ALERT, LogLevel::CRITICAL, LogLevel::ERROR,
            LogLevel::WARNING, LogLevel::NOTICE, LogLevel::INFO, LogLevel::DEBUG,
        ];
        if (!in_array($level, $valid, true)) {
            throw new \InvalidArgumentException("Invalid log level: {$level}");
        }

        return $level;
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
            return (string) $value;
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
            $out[$key] = self::sanitizeValue($value);
        }

        return $out;
    }

    private static function sanitizeValue(mixed $value): mixed
    {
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
                $out[$key] = self::sanitizeValue($item);
            }

            return $out;
        }
        if (is_object($value)) {
            if ($value instanceof \Stringable) {
                return (string) $value;
            }

            return ['__class' => $value::class, 'properties' => self::sanitizeValue(get_object_vars($value))];
        }
        if (is_float($value) && !is_finite($value)) {
            return (string) $value;
        }

        return $value;
    }
}
