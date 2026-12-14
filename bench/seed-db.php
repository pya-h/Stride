<?php

declare(strict_types=1);

// Deterministic SQLite fixture shared by every bench app:
//   php bench/seed-db.php <path-to-bench.sqlite> [rows]
//
// Schema (no unique email on purpose: the write scenario inserts
// duplicates across runs):
//   users(id INTEGER PRIMARY KEY, name TEXT, email TEXT, age INTEGER)
// Row i: name "user{i}", email "user{i}@example.com", age 20 + (i % 50).

$path = $argv[1] ?? null;
$rows = isset($argv[2]) ? (int) $argv[2] : 1000;
if (!is_string($path) || $path === '' || $rows < 1) {
    fwrite(STDERR, "usage: php bench/seed-db.php <bench.sqlite> [rows]\n");
    exit(2);
}

$directory = dirname($path);
if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
    fwrite(STDERR, "error: cannot create directory {$directory}\n");
    exit(1);
}
$pdo = new PDO('sqlite:' . $path, null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
// Recreate in place (never unlink): a running server may hold the file open.
$pdo->exec('PRAGMA busy_timeout = 30000');
$pdo->exec('DROP TABLE IF EXISTS users');
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, email TEXT NOT NULL, age INTEGER NOT NULL)');
$insert = $pdo->prepare('INSERT INTO users (id, name, email, age) VALUES (?, ?, ?, ?)');
$pdo->beginTransaction();
for ($i = 1; $i <= $rows; $i++) {
    $insert->execute([$i, 'user' . $i, 'user' . $i . '@example.com', 20 + ($i % 50)]);
}
$pdo->commit();

printf("seeded %d rows into %s\n", $rows, $path);
