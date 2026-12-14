<?php

declare(strict_types=1);

namespace Bench\Slim;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class Users
{
    public static function db(): \PDO
    {
        static $pdo = null;
        if ($pdo instanceof \PDO) {
            return $pdo;
        }
        $path = getenv('BENCH_DB') ?: dirname(__DIR__) . '/var/bench.sqlite';
        $pdo = new \PDO('sqlite:' . $path, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        return $pdo;
    }

    /** @return array{name:string, email:string, age:int}|null */
    public static function validUser(ServerRequestInterface $request): ?array
    {
        $data = json_decode((string) $request->getBody(), true);
        if (!is_array($data)) {
            return null;
        }
        $name = $data['name'] ?? null;
        $email = $data['email'] ?? null;
        $age = $data['age'] ?? 18;
        if (!is_string($name) || strlen($name) < 2 || strlen($name) > 50) {
            return null;
        }
        if (!is_string($email) || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }
        if (!is_int($age) || $age < 18 || $age > 120) {
            return null;
        }

        return ['name' => $name, 'email' => $email, 'age' => $age];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id:int, name:string, email:string, age:int}
     */
    public static function row(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'email' => (string) $row['email'],
            'age' => (int) $row['age'],
        ];
    }
}
