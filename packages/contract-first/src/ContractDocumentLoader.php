<?php

declare(strict_types=1);

namespace Stride\ContractFirst;

use InvalidArgumentException;

final class ContractDocumentLoader
{
    /**
     * @return array<string, mixed>
     */
    public function load(string $path): array
    {
        if (!is_file($path)) {
            throw new InvalidArgumentException("contract document not found: {$path}");
        }

        $source = (string) file_get_contents($path);
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($extension, ['json'], true)) {
            $document = json_decode($source, true);
            if (!is_array($document)) {
                throw new InvalidArgumentException('contract document is not valid JSON');
            }

            return $document;
        }

        if (function_exists('yaml_parse')) {
            $document = yaml_parse($source);
            if (!is_array($document)) {
                throw new InvalidArgumentException('contract document is not valid YAML');
            }

            return $document;
        }

        return $this->parseYamlSubset($source);
    }

    /** @return array<string, mixed> */
    private function parseYamlSubset(string $source): array
    {
        $lines = [];
        foreach (preg_split('/\R/', $source) ?: [] as $lineNumber => $line) {
            $line = rtrim($line);
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                continue;
            }
            $indent = strlen($line) - strlen(ltrim($line, ' '));
            $text = trim($line);
            if ($text === '---' || $text === '...') {
                continue;
            }
            $text = trim($this->stripYamlComment($text));
            if ($text === '') {
                continue;
            }
            $lines[] = [$indent, $text, $lineNumber + 1];
        }
        if ($lines === []) {
            throw new InvalidArgumentException('contract document is empty');
        }
        [$value, $index] = $this->parseYamlBlock($lines, 0, $lines[0][0]);
        if (!is_array($value) || $index !== count($lines)) {
            throw new InvalidArgumentException('unsupported YAML structure near line ' . ($lines[min($index, count($lines) - 1)][2] ?? 1));
        }

        return $value;
    }

    /**
     * @param list<array{int, string, int}> $lines
     * @return array{mixed, int}
     */
    private function parseYamlBlock(array $lines, int $index, int $indent): array
    {
        $sequence = $this->isSequenceLine($lines[$index][1]);
        if ($sequence) {
            $result = [];
            while ($index < count($lines) && $lines[$index][0] === $indent && $this->isSequenceLine($lines[$index][1])) {
                $item = $lines[$index][1] === '-' ? '' : trim(substr($lines[$index][1], 2));
                $index++;
                if ($item === '') {
                    if ($index < count($lines) && $lines[$index][0] > $indent) {
                        [$child, $index] = $this->parseYamlBlock($lines, $index, $lines[$index][0]);
                        $result[] = $child;
                    } else {
                        $result[] = null;
                    }
                } elseif ($this->isYamlMappingEntry($item)) {
                    [$key, $value] = $this->splitYamlEntry($item);
                    if ($value === '') {
                        $entry = [$key => null];
                        if ($index < count($lines) && $lines[$index][0] > $indent) {
                            [$child, $index] = $this->parseYamlBlock($lines, $index, $lines[$index][0]);
                            $entry[$key] = $child;
                        }
                    } else {
                        $entry = [$key => $this->parseYamlScalar($value)];
                    }
                    if ($index < count($lines) && $lines[$index][0] > $indent) {
                        [$child, $index] = $this->parseYamlBlock($lines, $index, $lines[$index][0]);
                        if (is_array($child)) {
                            $entry = array_replace($entry, $child);
                        }
                    }
                    $result[] = $entry;
                } else {
                    $result[] = $this->parseYamlScalar($item);
                }
            }

            return [$result, $index];
        }

        $result = [];
        while ($index < count($lines) && $lines[$index][0] === $indent && !$this->isSequenceLine($lines[$index][1])) {
            [$key, $rawValue] = $this->splitYamlEntry($lines[$index][1]);
            $index++;
            if ($rawValue === '') {
                if ($index < count($lines) && $lines[$index][0] > $indent) {
                    [$child, $index] = $this->parseYamlBlock($lines, $index, $lines[$index][0]);
                    $result[$key] = $child;
                } else {
                    $result[$key] = null;
                }
            } else {
                $result[$key] = $this->parseYamlScalar($rawValue);
            }
        }

        return [$result, $index];
    }

    private function isSequenceLine(string $line): bool
    {
        return $line === '-' || str_starts_with($line, '- ');
    }

    private function isYamlMappingEntry(string $line): bool
    {
        return $this->findYamlColon($line) !== null;
    }

    /** @return array{string, string} */
    private function splitYamlEntry(string $line): array
    {
        $colon = $this->findYamlColon($line);
        if ($colon === null) {
            throw new InvalidArgumentException('unsupported YAML line: ' . $line);
        }

        return [trim(substr($line, 0, $colon), "'\""), trim(substr($line, $colon + 1))];
    }

    private function findYamlColon(string $line): ?int
    {
        $quote = null;
        $depth = 0;
        $length = strlen($line);
        for ($i = 0; $i < $length; $i++) {
            $character = $line[$i];
            if ($quote !== null) {
                if ($quote === '"' && $character === '\\' && $i + 1 < $length) {
                    $i++;
                    continue;
                }
                if ($character === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($character === "'" || $character === '"') {
                $quote = $character;
            } elseif ($character === '[' || $character === '{') {
                $depth++;
            } elseif ($character === ']' || $character === '}') {
                $depth--;
            } elseif ($character === ':' && $depth === 0
                && ($i + 1 === $length || $line[$i + 1] === ' ' || $line[$i + 1] === "\t")) {
                return $i;
            }
        }

        return null;
    }

    private function parseYamlScalar(string $value): mixed
    {
        $value = trim($value);
        if ($value === 'null' || $value === '~') {
            return null;
        }
        if ($value === 'true') {
            return true;
        }
        if ($value === 'false') {
            return false;
        }
        if (is_numeric($value)) {
            return (str_contains($value, '.') || stripos($value, 'e') !== false) ? (float) $value : (int) $value;
        }
        if (strlen($value) >= 2 && str_starts_with($value, '"') && str_ends_with($value, '"')) {
            return stripcslashes(substr($value, 1, -1));
        }
        if (strlen($value) >= 2 && str_starts_with($value, "'") && str_ends_with($value, "'")) {
            return str_replace("''", "'", substr($value, 1, -1));
        }
        if (str_starts_with($value, '[') && str_ends_with($value, ']')) {
            $inner = trim(substr($value, 1, -1));
            if ($inner === '') {
                return [];
            }

            return array_map(
                fn (string $item): mixed => $this->parseYamlScalar(trim($item)),
                $this->splitYamlInlineArray($inner),
            );
        }
        if (str_starts_with($value, '{') && str_ends_with($value, '}')) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return $value;
    }

    /** @return list<string> */
    private function splitYamlInlineArray(string $inner): array
    {
        $items = [];
        $current = '';
        $quote = null;
        $depth = 0;
        $length = strlen($inner);
        for ($i = 0; $i < $length; $i++) {
            $ch = $inner[$i];
            if ($quote !== null) {
                $current .= $ch;
                if ($quote === '"' && $ch === '\\' && $i + 1 < $length) {
                    $current .= $inner[++$i];
                    continue;
                }
                if ($ch === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($ch === '"' || $ch === "'") {
                $quote = $ch;
                $current .= $ch;
            } elseif ($ch === '[' || $ch === '{') {
                $depth++;
                $current .= $ch;
            } elseif ($ch === ']' || $ch === '}') {
                $depth--;
                $current .= $ch;
            } elseif ($ch === ',' && $depth === 0) {
                $items[] = $current;
                $current = '';
            } else {
                $current .= $ch;
            }
        }
        if ($current !== '') {
            $items[] = $current;
        }

        return $items;
    }

    private function stripYamlComment(string $line): string
    {
        $quote = null;
        $depth = 0;
        for ($i = 0, $count = strlen($line); $i < $count; $i++) {
            $character = $line[$i];
            if ($quote !== null) {
                if ($quote === '"' && $character === '\\' && $i + 1 < $count) {
                    $i++;
                    continue;
                }
                if ($character === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($character === '"' || $character === "'") {
                $quote = $character;
            } elseif ($character === '[' || $character === '{') {
                $depth++;
            } elseif ($character === ']' || $character === '}') {
                $depth--;
            } elseif ($character === '#' && $depth <= 0) {
                if ($i === 0 || $line[$i - 1] === ' ' || $line[$i - 1] === "\t") {
                    return substr($line, 0, $i);
                }
            }
        }

        return $line;
    }
}
