<?php

declare(strict_types=1);

namespace Stride\Compiler;

final class Discovery
{
    /**
     * @param list<string> $paths absolute directories
     * @return list<DiscoveredClass>
     */
    public function scan(array $paths): array
    {
        $found = [];
        foreach ($paths as $path) {
            if (!is_dir($path)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') {
                    continue;
                }
                foreach ($this->classesInFile($file->getPathname()) as $class) {
                    $found[$class->class] = $class;
                }
            }
        }

        ksort($found);

        return array_values($found);
    }

    /** @return list<DiscoveredClass> */
    private function classesInFile(string $file): array
    {
        $source = file_get_contents($file);
        if ($source === false) {
            return [];
        }

        $tokens = token_get_all($source);
        $namespace = '';
        $classes = [];
        $count = count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token)) {
                continue;
            }

            if ($token[0] === T_NAMESPACE) {
                $namespace = '';
                for ($j = $i + 1; $j < $count; $j++) {
                    $part = $tokens[$j];
                    if (is_array($part) && in_array($part[0], [T_STRING, T_NAME_QUALIFIED, T_NS_SEPARATOR], true)) {
                        $namespace .= $part[1];
                        continue;
                    }
                    if ($part === ';' || $part === '{') {
                        break;
                    }
                }
                continue;
            }

            if (!in_array($token[0], [T_CLASS, T_INTERFACE, T_ENUM, T_TRAIT], true)) {
                continue;
            }

            $previous = $this->previousSignificant($tokens, $i);
            if ($previous === T_DOUBLE_COLON || $previous === T_NEW) {
                continue;
            }

            $next = $tokens[$i + 1] ?? null;
            $nameIndex = $i + 1;
            while (is_array($next) && in_array($next[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                $next = $tokens[++$nameIndex] ?? null;
            }
            if (!is_array($next) || $next[0] !== T_STRING) {
                continue;
            }

            $kind = match ($token[0]) {
                T_CLASS => 'class',
                T_INTERFACE => 'interface',
                T_ENUM => 'enum',
                T_TRAIT => 'trait',
            };

            $classes[] = new DiscoveredClass(
                class: $namespace === '' ? $next[1] : $namespace . '\\' . $next[1],
                file: $file,
                line: $token[2],
                kind: $kind,
            );
        }

        return $classes;
    }

    /** @param list<array{0:int,1:string,2:int}|string> $tokens */
    private function previousSignificant(array $tokens, int $index): ?int
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return is_array($token) ? $token[0] : null;
        }

        return null;
    }
}
