<?php

declare(strict_types=1);

// examples/middleware-auth.php
// Demonstrates middleware pipeline, authentication, and request-scoped services

namespace App;

use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Middleware;
use Stride\Attributes\Provider;
use Stride\Http\MiddlewareInterface;
use Stride\Http\Request;
use Stride\Http\Response;
use Closure;

#[Provider(scope: 'request')]
final class AuthContext
{
  public ?string $userId = null;
  public bool $authenticated = false;
}

final class AuthMiddleware implements MiddlewareInterface
{
  public function handle(Request $request, Closure $next): Response
  {
  $token = $request->header('authorization');
  if ($token === null || !str_starts_with($token, 'Bearer ')) {
  return Response::json(['error' => 'unauthorized'], 401);
  }

  $request->headers['x-authenticated'] = 'true';

  return $next($request);
  }
}

#[Controller]
#[Middleware(AuthMiddleware::class)]
final class ProtectedController
{
  public function __construct(private readonly AuthContext $auth)
  {
  }

  #[Get('/protected', name: 'protected')]
  public function index(): array
  {
  return ['message' => 'You accessed protected data', 'authenticated' => true];
  }
}