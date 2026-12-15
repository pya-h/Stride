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
                try {
                    return (string) $value;
                } catch (\Throwable) {
                    return ['__class' => $value::class, '__error' => '__toString() failed'];
                }
            }

            return ['__class' => $value::class, 'properties' => self::sanitizeValue(get_object_vars($value))];
        }
        if (is_float($value) && !is_finite($value)) {
            return (string) $value;
        }

        return $value;
    }
}
