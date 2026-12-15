<?php

declare(strict_types=1);

namespace Stride\Compiler;

/**
 * A compile-time generator hook. Optional packages (or apps) implement this
 * to emit extra files during `stride build` — for example a typed ORM
 * client generated from entity classes. The core knows only this interface;
 * generators are listed in config (`generators`) and run after the graph is
 * built, before artifacts are written.
 *
 * Implementations must have a no-argument constructor and be deterministic:
 * the same sources must always produce byte-identical files.
 */
interface Generator
{
    /**
     * @return array<string, string> root-relative file path => contents
     *                               (for example `app/Orm/Client.php`)
     */
    public function generate(GeneratorContext $context): array;
}
