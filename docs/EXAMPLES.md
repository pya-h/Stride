# Stride examples

**Status:** design draft v0.1, 2026-12-12. These examples describe the intended API. They
are the contract for the first implementation; small details may change when code meets
reality.

The design rationale is in [`.stuff/MODEL.md`](.stuff/MODEL.md). This file is the
developer-facing walkthrough.

---

## 1. Create a project

```bash
composer create-project stride/skeleton acme-api
cd acme-api
vendor/bin/stride dev
```

`stride dev` builds the app, starts PHP's built-in server, and rebuilds when a source file
changes.

A project looks like this:

```text
acme-api/
  app/
    AppModule.php
    HealthController.php
    Http/
      JsonErrors.php
      Middleware/
        RequestId.php
        RequireApiKey.php
    Users/
      UsersModule.php
      UserController.php
      UserService.php
      UserRepository.php
      InMemoryUserRepository.php
      CreateUserDto.php
  config/
    app.php
  public/
    index.php
  tests/
    UserApiTest.php
  vendor/
  composer.json
```

There is no `bootstrap/`, no service provider list, no route file. Modules are the
structure; attributes are the metadata.

---

## 2. The application module

```php
<?php
declare(strict_types=1);

namespace App;

use App\Users\UsersModule;
use Stride\Attributes\Module;

#[Module(
    imports: [UsersModule::class],
    controllers: [HealthController::class],
)]
final class AppModule {}
```

`#[Module]` is metadata. The class is never instantiated. The compiler starts at
`AppModule`, follows `imports`, and discovers the graph.

A feature module owns its providers, controllers and public surface:

```php
<?php
declare(strict_types=1);

namespace App\Users;

use Stride\Attributes\Module;

#[Module(
    controllers: [UserController::class],
    providers: [UserService::class, InMemoryUserRepository::class],
    bindings: [UserRepository::class => InMemoryUserRepository::class],
    exports: [UserService::class],
)]
final class UsersModule {}
```

- `providers` are singletons for the worker process.
- `bindings` map an interface to its implementation.
- `exports` are the providers other modules may inject. Without an export, a provider is
  private to its module. The compiler enforces this.

---

## 3. A provider and an interface binding

```php
<?php
declare(strict_types=1);

namespace App\Users;

interface UserRepository
{
    /** @return list<array{id:int,name:string,email:string,age:int}> */
    public function all(): array;

    /** @return array{id:int,name:string,email:string,age:int} */
    public function add(string $name, string $email, int $age): array;
}
```

```php
<?php
declare(strict_types=1);

namespace App\Users;

final class InMemoryUserRepository implements UserRepository
{
    /** @var list<array{id:int,name:string,email:string,age:int}> */
    private array $users = [];

    public function all(): array
    {
        return $this->users;
    }

    public function add(string $name, string $email, int $age): array
    {
        $user = [
            'id' => count($this->users) + 1,
            'name' => $name,
            'email' => $email,
            'age' => $age,
        ];
        $this->users[] = $user;

        return $user;
    }
}
```

The service depends on the interface, not the implementation:

```php
<?php
declare(strict_types=1);

namespace App\Users;

use Stride\Http\HttpException;

final class UserService
{
    public function __construct(private readonly UserRepository $users) {}

    public function search(string $q, int $page): array
    {
        $page = max(1, $page);
        $matches = array_values(array_filter(
            $this->users->all(),
            static fn (array $user): bool => $q === '' || str_contains($user['name'], $q),
        ));

        return ['page' => $page, 'items' => array_slice($matches, ($page - 1) * 20, 20)];
    }

    public function findOrFail(int $id): array
    {
        foreach ($this->users->all() as $user) {
            if ($user['id'] === $id) {
                return $user;
            }
        }

        throw new HttpException(404, 'user not found', 'user_not_found');
    }

    public function create(CreateUserDto $dto): array
    {
        return $this->users->add($dto->name, $dto->email, $dto->age);
    }
}
```

The compiler sees `UserRepository`, finds the binding, and generates
`new UserService(new InMemoryUserRepository())`. There is no `resolve()` call at runtime.

`InMemoryUserRepository` is a demo. In worker mode its array persists across requests,
which is exactly why providers must not hold request state. A database implementation would
be a lazy provider or a worker bootstrap concern later.

---

## 4. A DTO with validation

```php
<?php
declare(strict_types=1);

namespace App\Users;

use Stride\Validation\Attributes\{Email, Max, MaxLength, Min, MinLength};

final readonly class CreateUserDto
{
    public function __construct(
        #[MinLength(2), MaxLength(50)]
        public string $name,

        #[Email]
        public string $email,

        #[Min(18), Max(120)]
        public int $age = 18,
    ) {}
}
```

The attributes are read at build time. The compiler emits a validator like this, and the
runtime never walks a rule list:

```php
$name = $body['name'] ?? null;
if (!is_string($name)) {
    $errors['name'][] = 'required|string';
} elseif (Str::length($name) < 2) {
    $errors['name'][] = 'minLength:2';
} elseif (Str::length($name) > 50) {
    $errors['name'][] = 'maxLength:50';
}
```

`name` and `email` are required because they are non-nullable and have no default. `age`
uses its default when omitted. Unknown body fields are ignored in 1.0.

Validation failures become a `422` with stable codes:

```json
{
  "error": {
    "code": "validation_failed",
    "message": "The given data was invalid.",
    "details": {
      "name": ["minLength:2"],
      "email": ["email"]
    }
  }
}
```

---

## 5. A controller

```php
<?php
declare(strict_types=1);

namespace App\Users;

use App\Http\Middleware\RequireApiKey;
use Stride\Attributes\{Body, Controller, Get, Header, Middleware, Post, Query};
use Stride\Http\Response;

#[Controller('/users')]
final class UserController
{
    public function __construct(private readonly UserService $users) {}

    #[Get('')]
    public function index(#[Query] string $q = '', #[Query] int $page = 1): array
    {
        return $this->users->search($q, $page);
    }

    #[Get('/{id:int}')]
    public function show(int $id): array
    {
        return $this->users->findOrFail($id);
    }

    #[Post('')]
    public function create(#[Body] CreateUserDto $dto): Response
    {
        return Response::json($this->users->create($dto), 201);
    }

    #[Get('/me')]
    #[Middleware(RequireApiKey::class)]
    public function me(#[Header('X-Api-Key')] string $apiKey): array
    {
        return ['key' => $apiKey];
    }
}
```

Notes:

- `#[Controller('/users')]` is the prefix. `#[Get('')]` and `#[Get('/')]` both mean
  `GET /users`.
- Route parameters bind by name. The route declares the type inline (`{id:int}`), and the
  compiler checks it against the method signature.
- `#[Query]` parameters are coerced from strings. Defaults are respected.
- `#[Header('Name')]` binds a request header. The parameter is required unless nullable.
- `#[Body] Dto` runs the generated validator and passes the DTO.
- Returning an `array` becomes JSON 200. Return a `Response` when status or headers matter.
- `GET /users/me` is static, so it wins over `GET /users/{id:int}`; the compiler allows
  this and will warn if a dynamic route is fully shadowed.

A controller-level `#[Middleware(...)]` applies to every method in the class:

```php
#[Controller('/admin')]
#[Middleware(RequireApiKey::class)]
final class AdminController
{
    // ...
}
```

---

## 6. Middleware

```php
<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Stride\Http\{MiddlewareInterface, Request, Response};

final class RequestId implements MiddlewareInterface
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request)->withHeader('X-Request-Id', bin2hex(random_bytes(8)));
    }
}
```

```php
<?php
declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Stride\Config\Config;
use Stride\Http\{HttpException, MiddlewareInterface, Request, Response};

final class RequireApiKey implements MiddlewareInterface
{
    public function __construct(private readonly Config $config) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (!hash_equals($this->config->string('api.key'), $request->header('x-api-key') ?? '')) {
            throw new HttpException(401, 'invalid api key', 'invalid_api_key');
        }

        return $next($request);
    }
}
```

Global middleware is configured in `config/app.php`:

```php
'middleware' => [
    \App\Http\Middleware\RequestId::class,
],
```

Order:

1. global middleware, in config order (wraps routing, so it also runs on 404/405);
2. controller-level `#[Middleware]`, in declaration order;
3. method-level `#[Middleware]`, in declaration order;
4. the controller method.

A middleware used by a controller is implicitly a singleton provider in that controller's
module. Its constructor dependencies must be visible there. `Config` is always available.

---

## 7. Errors

Register a custom handler in config:

```php
'exception_handler' => \App\Http\JsonErrors::class,
```

```php
<?php
declare(strict_types=1);

namespace App\Http;

use Stride\Http\{ExceptionHandler, HttpException, Request, Response};
use Stride\Validation\ValidationException;
use Throwable;

final class JsonErrors implements ExceptionHandler
{
    public function render(Throwable $error, Request $request): Response
    {
        if ($error instanceof ValidationException) {
            return Response::json([
                'error' => [
                    'code' => 'validation_failed',
                    'message' => 'The given data was invalid.',
                    'details' => $error->errors,
                ],
            ], 422);
        }

        if ($error instanceof HttpException) {
            return Response::json([
                'error' => [
                    'code' => $error->errorCode,
                    'message' => $error->getMessage(),
                ],
            ], $error->status);
        }

        return Response::json([
            'error' => [
                'code' => 'internal_error',
                'message' => 'Internal server error.',
            ],
        ], 500);
    }
}
```

The default handler is equivalent for JSON APIs. In debug mode it may add the exception
class and location; production must not.

Router errors carry stable shapes:

```json
{"error":{"code":"not_found","message":"Not found."}}
```

```json
{"error":{"code":"method_not_allowed","message":"Method not allowed."}}
```

The 405 response includes an `Allow` header.

---

## 8. Configuration

```php
<?php
declare(strict_types=1);

use App\Http\JsonErrors;
use App\Http\Middleware\RequestId;
use function Stride\env;

return [
    'name' => 'Acme API',
    'debug' => env('APP_DEBUG', false),
    'prefix' => '',
    'middleware' => [RequestId::class],
    'exception_handler' => JsonErrors::class,
    'http' => [
        'max_body_bytes' => 1_048_576,
    ],
    'api' => [
        'key' => env('API_KEY', 'dev-key'),
    ],
];
```

`.env` (never committed):

```dotenv
APP_DEBUG=false
API_KEY=change-me
```

`env()` reads the real process environment first and falls back to `.env`. It parses
`true`, `false` and `null`. Config values that affect compilation (such as `prefix`,
`middleware` and `exception_handler`) are baked into the artifact; changing them requires a
rebuild. Runtime behavior (debug, limits, secrets) is read at boot.

Use config through injection, not globals:

```php
final class Clock
{
    public function __construct(private readonly Config $config) {}
}
```

```php
$name = $config->string('name');
$debug = $config->bool('debug');
$limit = $config->int('http.max_body_bytes');
```

---

## 9. Bootstrap

FPM / built-in server (`public/index.php`):

```php
<?php
declare(strict_types=1);

use App\AppModule;
use Stride\Application;

require dirname(__DIR__) . '/vendor/autoload.php';

Application::create(AppModule::class, root: dirname(__DIR__))->run();
```

Worker mode (experimental, needs the native extension; `server.php`):

```php
#!/usr/bin/env php
<?php
declare(strict_types=1);

use App\AppModule;
use Stride\Application;

require __DIR__ . '/vendor/autoload.php';

Application::create(AppModule::class, root: __DIR__)
    ->serve(host: '0.0.0.0', port: 8080, workers: 4);
```

```bash
php server.php
```

The same `AppModule`, the same compiled artifact, the same controllers. Only the process
model changes.

---

## 10. CLI

```bash
vendor/bin/stride build
vendor/bin/stride build --check
vendor/bin/stride build --engine=php
vendor/bin/stride check
vendor/bin/stride routes
vendor/bin/stride dev
vendor/bin/stride doctor
```

`stride build` output:

```text
stride 0.1.0
  discovered 34 classes in 18 ms
  checked 3 modules, 4 controllers, 12 routes, 9 providers
  wrote var/cache/stride/app.php          (21.4 kB)
  wrote var/cache/stride/routes.json      (1.8 kB)
  wrote var/cache/stride/manifest.php     (0.6 kB)
  engine: php (native core not loaded)
  built in 41 ms
```

`stride check` failure:

```text
error: route conflict: GET /users/{id:int} and GET /users/{slug:slug}
  at app/Users/UserController.php:24
  at app/Users/UserController.php:31
  hint: routes with the same path shape are ambiguous; use one type or a static segment
```

```text
error: cannot resolve App\Billing\StripeClient for App\Users\UserService
  at app/Users/UserService.php:11
  hint: add StripeClient to a module's providers, or bind an interface in bindings
```

`stride routes` output:

```text
GET     /health              App\HealthController::index
GET     /users               App\Users\UserController::index        q, page
GET     /users/{id:int}      App\Users\UserController::show
POST    /users               App\Users\UserController::create       body: CreateUserDto
GET     /users/me            App\Users\UserController::me           middleware: RequireApiKey
```

---

## 11. What the compiler emits

`var/cache/stride/routes.json`:

```json
{
  "routes": [
    {"id": 1, "method": "GET", "path": "/health", "types": {}},
    {"id": 2, "method": "GET", "path": "/users", "types": {}},
    {"id": 3, "method": "GET", "path": "/users/{id}", "types": {"id": "int"}},
    {"id": 4, "method": "POST", "path": "/users", "types": {}},
    {"id": 5, "method": "GET", "path": "/users/me", "types": {}}
  ]
}
```

`var/cache/stride/app.php` (trimmed — router and middleware wiring omitted):

```php
<?php
declare(strict_types=1);

// generated by stride build; edit the source, not this file
namespace App\Generated\G7f3a1c9e;

use App\Users\CreateUserDtoValidator;
use App\Users\InMemoryUserRepository;
use App\Users\UserController;
use App\Users\UserService;
use Stride\Http\Request;
use Stride\Http\Response;

final class CompiledApp
{
    public const SHOW_USER = 3;
    public const CREATE_USER = 4;

    public function __construct(
        private readonly UserController $userController,
        private readonly CreateUserDtoValidator $createUserValidator,
    ) {}

    public static function create(): self
    {
        $repository = new InMemoryUserRepository();
        $userService = new UserService($repository);

        return new self(
            new UserController($userService),
            new CreateUserDtoValidator(),
        );
    }

    public function dispatch(int $route, Request $request, array $params): Response
    {
        return match ($route) {
            self::SHOW_USER => Response::json(
                $this->userController->show((int) $params['id']),
            ),
            self::CREATE_USER => $this->userController->create(
                $this->createUserValidator->validate($request->json()),
            ),
            // ...
        };
    }
}
```

This is the whole trick. The wiring is plain PHP, generated once, readable in production,
and free of reflection and container lookups. The namespace hash is stable for the project
root, so multiple apps can be loaded in one process (useful in tests); `manifest.php`
records the generated FQCN.

---

## 12. Testing

`Stride\Testing\TestClient` boots the compiled app once and dispatches requests without
touching a SAPI:

```php
<?php
declare(strict_types=1);

namespace Tests;

use App\AppModule;
use PHPUnit\Framework\TestCase;
use Stride\Testing\TestClient;

final class UserApiTest extends TestCase
{
    private TestClient $client;

    protected function setUp(): void
    {
        $this->client = TestClient::for(AppModule::class, root: dirname(__DIR__, 2));
    }

    public function test_create_user(): void
    {
        $response = $this->client->post('/users', [
            'name' => 'Ada',
            'email' => 'ada@example.com',
        ]);
        $data = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(201, $response->status);
        self::assertSame('Ada', $data['name']);
    }

    public function test_validation_failure(): void
    {
        $response = $this->client->post('/users', ['name' => 'A', 'email' => 'nope']);
        $data = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(422, $response->status);
        self::assertArrayHasKey('email', $data['error']['details']);
    }
}
```

The same suite can run against the native engine with an environment flag; parity is part
of the native milestone.

---

## 13. NestJS to Stride

| NestJS | Stride |
|---|---|
| `@Module({...})` | `#[Module(...)]` |
| `@Controller('users')` | `#[Controller('/users')]` |
| `@Get(':id')` | `#[Get('/{id:int}')]` |
| `@Post()` | `#[Post('')]` |
| `@Injectable()` | not needed; `providers: [Service::class]` is the declaration |
| `@Inject(TOKEN)` | interface type + `bindings:` |
| `@Body()` | `#[Body]` |
| `@Query('page')` | `#[Query] int $page = 1` |
| `@Param('id')` | route param by name; no attribute |
| `@Headers('x-key')` | `#[Header('X-Key')]` |
| `@UseGuards()` | `#[Middleware(...)]` |
| `ValidationPipe` + `class-validator` | compiled DTO validator |
| `main.ts` | `public/index.php` |
| `nest build` | `stride build` |
| `nest start --watch` | `stride dev` |
| `@nestjs/testing` | `Stride\Testing\TestClient` |

The mapping is deliberate, but the execution model is not NestJS's: attributes are read at
build time, not at request time.

---

## 14. What is intentionally absent

- No ORM, migrations, query builder or database abstraction. Those are libraries.
- No auth, sessions or CSRF. Auth is middleware; sessions are a later package.
- No templating. Stride is a backend/API framework; return JSON or a `Response`.
- No PSR-7 request/response in the core. Adapters can be added.
- No file uploads/multipart parsing in 1.0.
- No queues, cron, WebSockets or streaming.
- No runtime reflection, no facades, no service locator, no annotations.

If an app needs one of these, it should be a package, not core. That keeps the framework
small and the request path honest.
