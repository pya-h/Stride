<?php

declare(strict_types=1);

namespace Stride\Config;

final class EnvFile
{
    /** @return list<string> */
    public static function keys(string $path): array
    {
        $keys = [];
        foreach (self::parse($path) as $key => $_) {
            $keys[] = (string) $key;
        }

        return $keys;
    }

    /**
     * @return array<string, string>
     */
    public static function parse(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return [];
        }

        $values = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $equals = strpos($line, '=');
            if ($equals === false) {
                continue;
            }
            $name = trim(substr($line, 0, $equals));
            $value = trim(substr($line, $equals + 1));
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
                $value = substr($value, 1, -1);
            }
            $values[$name] = $value;
        }

        return $values;
    }
}
