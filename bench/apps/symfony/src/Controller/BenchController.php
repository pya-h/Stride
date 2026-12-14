<?php

declare(strict_types=1);

namespace App\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class BenchController
{
    #[Route('/health', methods: ['GET'])]
    public function health(): JsonResponse
    {
        return new JsonResponse(['ok' => true]);
    }

    #[Route('/users/{id}', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id): JsonResponse
    {
        return new JsonResponse(['id' => $id, 'label' => 'user-' . $id]);
    }

    #[Route('/users', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $user = self::validUser($request);
        if ($user === null) {
            return new JsonResponse(['error' => 'validation_failed'], 422);
        }

        return new JsonResponse(['id' => 1001] + $user, 201);
    }

    #[Route('/middleware', methods: ['GET'])]
    public function middleware(): JsonResponse
    {
        // Symfony has no per-route middleware primitive; the route layer is
        // represented here after the three global response listeners.
        $response = new JsonResponse(['ok' => true, 'middleware' => 4]);
        $response->headers->set('x-bench-mw-4', '1');

        return $response;
    }

    #[Route('/db/user/{id}', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function dbShow(int $id): JsonResponse
    {
        $stmt = self::db()->prepare('SELECT id, name, email, age FROM users WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row === false) {
            return new JsonResponse(['error' => 'user_not_found'], 404);
        }

        return new JsonResponse(self::row($row));
    }

    #[Route('/db/users', methods: ['GET'])]
    public function dbIndex(Request $request): JsonResponse
    {
        $n = max(1, min(100, (int) $request->query->get('n', '10')));
        $stmt = self::db()->prepare('SELECT id, name, email, age FROM users WHERE id = ?');
        $rows = [];
        for ($id = 1; $id <= $n; $id++) {
            $stmt->execute([$id]);
            $row = $stmt->fetch();
            if ($row !== false) {
                $rows[] = self::row($row);
            }
        }

        return new JsonResponse($rows);
    }

    #[Route('/db/users', methods: ['POST'])]
    public function dbCreate(Request $request): JsonResponse
    {
        $user = self::validUser($request);
        if ($user === null) {
            return new JsonResponse(['error' => 'validation_failed'], 422);
        }
        $db = self::db();
        $db->beginTransaction();
        $stmt = $db->prepare('INSERT INTO users (name, email, age) VALUES (?, ?, ?)');
        $stmt->execute([$user['name'], $user['email'], $user['age']]);
        $id = (int) $db->lastInsertId();
        $db->commit();

        return new JsonResponse(['id' => $id] + $user, 201);
    }

    private static function db(): \PDO
    {
        static $pdo = null;
        if ($pdo instanceof \PDO) {
            return $pdo;
        }
        $path = $_SERVER['BENCH_DB'] ?? getenv('BENCH_DB') ?: dirname(__DIR__, 2) . '/var/bench.sqlite';
        $pdo = new \PDO('sqlite:' . $path, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        return $pdo;
    }

    /** @return array{name:string, email:string, age:int}|null */
    private static function validUser(Request $request): ?array
    {
        $data = json_decode($request->getContent(), true);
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
    private static function row(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'email' => (string) $row['email'],
            'age' => (int) $row['age'],
        ];
    }
}
