<?php

declare(strict_types=1);

use function Stride\Tests\assertSame;
use function Stride\Tests\fail;
use function Stride\Tests\repositoryRoot;
use function Stride\Tests\runCommand;
use function Stride\Tests\tempDirectory;
use function Stride\Tests\test;

test('bench: seed script creates the deterministic users fixture', function (): void {
    $dir = tempDirectory('bench-seed');
    $path = $dir . '/bench.sqlite';
    $seed = runCommand([PHP_BINARY, repositoryRoot() . '/bench/seed-db.php', $path, '100']);
    assertSame(0, $seed['code'], $seed['stderr']);

    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $countStmt = $pdo->query('SELECT COUNT(*) FROM users');
    if ($countStmt === false) {
        fail('count query failed');
    }
    assertSame(100, (int) $countStmt->fetchColumn());
    $rowStmt = $pdo->query('SELECT id, name, email, age FROM users WHERE id = 42');
    if ($rowStmt === false) {
        fail('row query failed');
    }
    $row = $rowStmt->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
        fail('seeded row 42 missing');
    }
    assertSame(['id' => 42, 'name' => 'user42', 'email' => 'user42@example.com', 'age' => 62], [
        'id' => (int) $row['id'],
        'name' => (string) $row['name'],
        'email' => (string) $row['email'],
        'age' => (int) $row['age'],
    ]);

    // Reseeding replaces rows instead of appending. Close this connection
    // first so its read locks do not block the seed subprocess.
    $row = null;
    $rowStmt = null;
    $countStmt = null;
    $pdo = null;
    $seedAgain = runCommand([PHP_BINARY, repositoryRoot() . '/bench/seed-db.php', $path, '10']);
    assertSame(0, $seedAgain['code'], $seedAgain['stderr']);
    $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $countAgainStmt = $pdo->query('SELECT COUNT(*) FROM users');
    if ($countAgainStmt === false) {
        fail('count query failed after reseed');
    }
    assertSame(10, (int) $countAgainStmt->fetchColumn());
});
