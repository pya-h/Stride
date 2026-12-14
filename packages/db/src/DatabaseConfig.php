<?php

declare(strict_types=1);

namespace Stride\Db;

use Stride\Config\Config;

final class DatabaseConfig
{
    /**
     * @param array<int, mixed> $options
     */
    public function __construct(
        public readonly string $dsn,
        public readonly ?string $username = null,
        public readonly ?string $password = null,
        public readonly array $options = [],
        public readonly string $name = 'default',
    ) {}

    public static function fromConfig(Config $config, ?string $connection = null): self
    {
        $name = $connection
            ?? (is_string($config->get('database.default')) ? $config->get('database.default') : null)
            ?? 'default';

        /** @var mixed $entry */
        $entry = $config->get('database.connections.' . $name);
        if (!is_array($entry)) {
            // flat shorthand: database => ['dsn' => ...]
            $flat = $config->get('database');
            $entry = is_array($flat) && isset($flat['dsn']) ? $flat : null;
        }
        if (!is_array($entry)) {
            throw new ConnectionException("Database connection [{$name}] is not configured (config key database.connections.{$name} or database.dsn).");
        }

        $dsn = $entry['dsn'] ?? null;
        if (!is_string($dsn) || $dsn === '') {
            throw new ConnectionException("Database connection [{$name}] is missing a string 'dsn'.");
        }

        $username = $entry['username'] ?? $entry['user'] ?? null;
        $password = $entry['password'] ?? $entry['pass'] ?? null;
        $options = $entry['options'] ?? [];

        if ($username !== null && !is_string($username)) {
            throw new ConnectionException("Database connection [{$name}] option 'username' must be a string or null.");
        }
        if ($password !== null && !is_string($password)) {
            throw new ConnectionException("Database connection [{$name}] option 'password' must be a string or null.");
        }
        if (!is_array($options)) {
            throw new ConnectionException("Database connection [{$name}] option 'options' must be an array.");
        }

        return new self($dsn, $username, $password, $options, $name);
    }
}
