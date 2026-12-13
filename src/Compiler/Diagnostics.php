<?php

declare(strict_types=1);

namespace Stride\Compiler;

final class Diagnostics
{
    /** @var list<Diagnostic> */
    private array $items = [];

    public function error(string $message, ?string $file = null, ?int $line = null, ?string $hint = null): void
    {
        $this->items[] = new Diagnostic('error', $message, $file, $line, $hint);
    }

    public function warning(string $message, ?string $file = null, ?int $line = null, ?string $hint = null): void
    {
        $this->items[] = new Diagnostic('warning', $message, $file, $line, $hint);
    }

    public function hasErrors(): bool
    {
        foreach ($this->items as $item) {
            if ($item->severity === 'error') {
                return true;
            }
        }

        return false;
    }

    /** @return list<Diagnostic> */
    public function all(): array
    {
        return $this->items;
    }
}
