<?php

declare(strict_types=1);

// Plain-PHP baseline for the real-HTTP benchmark: no framework, manual
// routing/validation/PDO. Implements the same S0-S6 scenarios as the
// Stride/Slim/Symfony fixtures so overhead is comparable.

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

function bench_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $dbPath = getenv('BENCH_DB') ?: dirname(__DIR__) . '/var/bench.sqlite';
    $pdo = new PDO('sqlite:' . $dbPath, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    return $pdo;
}

function bench_json(mixed $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
}

/** @return array{name:string, email:string, age:int}|null validated body or null */
function bench_valid_user(): ?array
{
    $raw = file_get_contents('php://input');
    $data = json_decode(is_string($raw) ? $raw : '', true);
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
function bench_row(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'name' => (string) $row['name'],
        'email' => (string) $row['email'],
        'age' => (int) $row['age'],
    ];
}

if ($method === 'GET' && $path === '/health') {
    bench_json(['ok' => true]);
} elseif ($method === 'GET' && preg_match('#^/users/(\d+)$#', $path, $m) === 1) {
    bench_json(['id' => (int) $m[1], 'label' => 'user-' . $m[1]]);
} elseif ($method === 'POST' && $path === '/users') {
    $user = bench_valid_user();
    if ($user === null) {
        bench_json(['error' => 'validation_failed'], 422);
    } else {
        bench_json(['id' => 1001] + $user, 201);
    }
} elseif ($method === 'GET' && $path === '/middleware') {
    header('x-bench-mw-1: 1');
    header('x-bench-mw-2: 1');
    header('x-bench-mw-3: 1');
    header('x-bench-mw-4: 1');
    bench_json(['ok' => true, 'middleware' => 4]);
} elseif ($method === 'GET' && preg_match('#^/db/user/(\d+)$#', $path, $m) === 1) {
    $stmt = bench_db()->prepare('SELECT id, name, email, age FROM users WHERE id = ?');
    $stmt->execute([(int) $m[1]]);
    $row = $stmt->fetch();
    if ($row === false) {
        bench_json(['error' => 'user_not_found'], 404);
    } else {
        bench_json(bench_row($row));
    }
} elseif ($method === 'GET' && $path === '/db/users') {
    $n = max(1, min(100, (int) ($_GET['n'] ?? 10)));
    $stmt = bench_db()->prepare('SELECT id, name, email, age FROM users WHERE id = ?');
    $rows = [];
    for ($id = 1; $id <= $n; $id++) {
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row !== false) {
            $rows[] = bench_row($row);
        }
    }
    bench_json($rows);
} elseif ($method === 'POST' && $path === '/db/users') {
    $user = bench_valid_user();
    if ($user === null) {
        bench_json(['error' => 'validation_failed'], 422);
    } else {
        $db = bench_db();
        $db->beginTransaction();
        $stmt = $db->prepare('INSERT INTO users (name, email, age) VALUES (?, ?, ?)');
        $stmt->execute([$user['name'], $user['email'], $user['age']]);
        $id = (int) $db->lastInsertId();
        $db->commit();
        bench_json(['id' => $id] + $user, 201);
    }
} else {
    bench_json(['error' => 'not_found'], 404);
}
