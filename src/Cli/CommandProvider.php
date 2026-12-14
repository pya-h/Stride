<?php

declare(strict_types=1);

namespace Stride\Cli;

/**
 * Optional CLI commands contributed by an installed package.
 *
 * Register via config: 'cli' => ['providers' => [MyProvider::class]].
 * Providers are loaded only when configured; unused packages cost nothing.
 */
interface CommandProvider
{
    /**
     * @return list<array{name: string, description: string}>
     */
    public function commands(): array;

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $options parsed CLI options
     */
    public function handle(string $command, string $root, array $config, array $options): int;
}
