<?php

declare(strict_types=1);

use Bench\Slim\Json;
use Bench\Slim\Users;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Factory\AppFactory;

require dirname(__DIR__) . '/vendor/autoload.php';

$app = AppFactory::create();
$app->addRoutingMiddleware();
$app->addErrorMiddleware(false, true, true);

// Three global middleware (Slim runs them LIFO; headers still all apply).
foreach (['x-bench-mw-3' => '1', 'x-bench-mw-2' => '1', 'x-bench-mw-1' => '1'] as $header => $value) {
    $app->add(static function (ServerRequestInterface $request, RequestHandlerInterface $handler) use ($header, $value): ResponseInterface {
        return $handler->handle($request)->withHeader($header, $value);
    });
}

$app->get('/health', static function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
    return Json::respond($response, ['ok' => true]);
});

$app->get('/users/{id}', static function (ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface {
    $id = (int) $args['id'];

    return Json::respond($response, ['id' => $id, 'label' => 'user-' . $id]);
});

$app->post('/users', static function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
    $user = Users::validUser($request);
    if ($user === null) {
        return Json::respond($response, ['error' => 'validation_failed'], 422);
    }

    return Json::respond($response, ['id' => 1001] + $user, 201);
});

$app->get('/middleware', static function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
    return Json::respond($response, ['ok' => true, 'middleware' => 4]);
})->add(static function (ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface {
    return $handler->handle($request)->withHeader('x-bench-mw-4', '1');
});

$app->get('/db/user/{id}', static function (ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface {
    $stmt = Users::db()->prepare('SELECT id, name, email, age FROM users WHERE id = ?');
    $stmt->execute([(int) $args['id']]);
    $row = $stmt->fetch();
    if ($row === false) {
        return Json::respond($response, ['error' => 'user_not_found'], 404);
    }

    return Json::respond($response, Users::row($row));
});

$app->get('/db/users', static function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
    $query = $request->getQueryParams();
    $n = max(1, min(100, (int) ($query['n'] ?? 10)));
    $stmt = Users::db()->prepare('SELECT id, name, email, age FROM users WHERE id = ?');
    $rows = [];
    for ($id = 1; $id <= $n; $id++) {
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if ($row !== false) {
            $rows[] = Users::row($row);
        }
    }

    return Json::respond($response, $rows);
});

$app->post('/db/users', static function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
    $user = Users::validUser($request);
    if ($user === null) {
        return Json::respond($response, ['error' => 'validation_failed'], 422);
    }
    $db = Users::db();
    $db->beginTransaction();
    $stmt = $db->prepare('INSERT INTO users (name, email, age) VALUES (?, ?, ?)');
    $stmt->execute([$user['name'], $user['email'], $user['age']]);
    $id = (int) $db->lastInsertId();
    $db->commit();

    return Json::respond($response, ['id' => $id] + $user, 201);
});

$app->run();
