<?php

declare(strict_types=1);

namespace Stride\Compiler;

final readonly class Diagnostic
{
    public function __construct(
        public string $severity,
        public string $message,
        public ?string $file = null,
        public ?int $line = null,
        public ?string $hint = null,
    ) {}

    public function format(): string
    {
        $text = $this->severity . ': ' . $this->message;
        if ($this->file !== null) {
            $text .= "\n  at " . $this->file . ($this->line !== null ? ':' . $this->line : '');
        }
        if ($this->hint !== null) {
            $text .= "\n  hint: " . $this->hint;
        }

        return $text;
    }
}
