# Stride examples

**Status:** design v1.0 (unified), 2026-12-12. These examples describe the intended API. They
are the contract for the first implementation; small details may change when code meets
reality.

The design rationale is maintained in the project's private design notes. This file is the developer-facing
walkthrough. Examples show the concise inferred form; every explicit form still works.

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
    bindings: [UserRepository::class => InMemoryUserRepository::class],
)]
final class UsersModule {}
```

- `providers` are singletons for the worker process. Provider classes reachable from
  controllers, middleware, binding implementations, exports and exception handlers are
  registered automatically; unused discovered classes are never registered.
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
use Stride\Attributes\{Controller, Get, Header, Middleware, Post, Returns, Throws};

#[Controller('/users')]
final class UserController
{
    public function __construct(private readonly UserService $users) {}

    #[Get]
    public function index(string $q = '', int $page = 1): array
    {
        return $this->users->search($q, $page);
    }

    #[Get('/{id:int}')]
    #[Returns(200, UserDto::class)]
    public function show(int $id): array
    {
        return $this->users->findOrFail($id);
    }

    #[Post]
    #[Returns(201, UserDto::class)]
    #[Throws(EmailAlreadyUsed::class, 409)]
    public function create(CreateUserDto $dto): array
    {
        return $this->users->create($dto);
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

- `#[Controller('/users')]` is the prefix. `#[Get]` with no argument is shorthand for
  `#[Get]`; `#[Get('/')]` is also equivalent.
- Route parameters bind by name. The route declares the type inline (`{id:int}`), and the
  compiler checks it against the method signature.
- `string $q` and `int $page` are inferred as query parameters because they are not route
  parameters and have defaults. They are coerced from strings. The explicit form is
  `#[Query] string $q = ''`; explicit attributes always win.
- `CreateUserDto $dto` is inferred as a body DTO on `POST`. The explicit form is
  `#[Body] CreateUserDto $dto`.
- `#[Header('Name')]` is never inferred; a request header name rarely matches a PHP variable
  name. The parameter is required unless nullable.
- Returning an `array` becomes JSON 200. Return an HTTP `Response` when status or headers
  matter. When a controller returns an HTTP `Response`, the returned response wins;
  do not duplicate its status with `#[Returns]`.
- `#[Returns(200, UserDto::class)]` adds a checked response contract and OpenAPI schema.
  It is optional; without it the normal return rules apply.
- `#[Response]` is a deprecated alias for `#[Returns]`.
- `#[Throws(EmailAlreadyUsed::class, 409)]` compiles a `catch` block for that exception.
  Unmapped exceptions still reach the configured `ExceptionHandler`.
- `GET /users/me` is static, so it wins over `GET /users/{id:int}`; the compiler allows
  this and warns if a dynamic route is fully shadowed.
- `stride routes` prints every inferred binding, so nothing is hidden.

A controller-level `#[Middleware(...)]` applies to every method in the class:

```php
#[Controller('/admin')]
#[Middleware(RequireApiKey::class)]
final class AdminController
{
    // ...
}
```

Optional and constrained route parameters:

```php
#[Get('/search/{term:slug?}')]              // /search and /search/{term}
#[Get('/page/{page:int=1}')]                // /page and /page/{n}; default 1
#[Get('/page/{page:int(min=1,max=500)}')]   // numeric constraint, checked after the walk
public function page(int $page = 1): array { /* ... */ }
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

The compiler knows the exact middleware list per route and generates one handler per route.
The `$next` chain is built the first time a route is used and cached on the app instance: in
FPM that is one build per request; in worker mode it is reused for the life of the process.
No new middleware interface is required.

Guards and interceptors are middleware with intent, not separate concepts:

```php
// guard: decide before the handler (route params are already bound)
final class RequireRole implements MiddlewareInterface
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->header('x-role') !== 'admin') {
            throw new HttpException(403, 'Forbidden.', 'forbidden');
        }

        return $next($request);
    }
}

// interceptor: transform on the way through
final class Timing implements MiddlewareInterface
{
    public function handle(Request $request, Closure $next): Response
    {
        $started = hrtime(true);
        $response = $next($request);

        return $response->withHeader('x-elapsed-ns', (string) (hrtime(true) - $started));
    }
}
```

Streaming, SSE and conditional GET are opt-in response features:

```php
#[Get('/events')]
public function events(): HttpResponse
{
    return HttpResponse::sse(['tick', ['event' => 'done', 'data' => 'finished']]);
}

#[Get('/download')]
public function download(): HttpResponse
{
    return HttpResponse::streamFile('/var/data/report.csv'); // bounded memory, content-length set
}

#[Get('/profile')]
#[Cache(maxAge: 60, etag: true)] // strong ETag; matching If-None-Match answers 304
public function profile(): array
{
    return ['name' => 'Ada'];
}
```

---

## 7. Providers: lazy and request-scoped

By default every provider is an eager worker singleton. Two opt-in options cover the cases
NestJS handles with `LazyModule` and `Scope.REQUEST`.

### 7.1 Lazy providers

```php
#[Provider(lazy: true)]
final class StripeClient
{
    public function __construct(private readonly Config $config) {}
}
```

The generated app holds a nullable `StripeClient` and constructs it on first use, once per
worker. Routes that never call it never pay for it. A lazy provider may be injected into
another lazy provider, but not into an eager provider unless the optional interface-proxy
mode is enabled (MODEL §9.3). The compiler prints the boot plan:

```bash
vendor/bin/stride graph --boot
```

### 7.2 Request-scoped providers

```php
#[Provider(scope: 'request')]
final class CurrentUser
{
    public function __construct(private readonly Request $request) {}

    public function id(): int
    {
        return (int) ($this->request->header('x-user-id') ?? 0);
    }
}
```

A request-scoped provider is constructed once per request, on first use, into a local scope
array owned by the generated handler. Handlers receive it as a method parameter:

```php
#[Get('/me')]
public function me(CurrentUser $user): array
{
    return ['id' => $user->id()];
}
```

Rules the compiler enforces:

- a request-scoped provider may inject `Request`, worker singletons and other
  request-scoped providers;
- a worker singleton, controller or middleware may **not** inject a request-scoped
  provider;
- nothing request-scoped is ever stored on the app object, so worker mode cannot leak it.

### 7.3 URL generation

Route names default to `<controller prefix segments>.<handler>`, and `#[Name]` overrides
them. The built-in `Urls` provider (available like `Config`) generates paths and validates
parameters:

```php
final class UserController
{
    public function __construct(
        private readonly UserService $users,
        private readonly Urls $urls,
    ) {}

    #[Post]
    public function create(CreateUserDto $dto): array
    {
        $user = $this->users->create($dto);

        return $user;
    }
}
```

Unknown names, missing parameters and extra parameters are compile errors when the call uses
literal arguments; dynamic calls throw a clear exception at runtime.

---

## 8. Errors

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

### 8.1 Compiled exception mapping

Declare the exceptions a route can raise; the compiler generates the `catch` blocks:

```php
#[Post('/charge')]
#[Throws(StripeCardDeclined::class, 402, code: 'card_declined', message: 'Card declined.')]
#[Throws(StripeApiDown::class, 502)]
#[Throws(ValidationException::class, 422)]
public function charge(CreateChargeDto $dto): Response
{
    return $this->payments->charge($dto);
}
```

- The status is required; the code defaults to the snake_case exception short name; the
  message defaults to a safe public message.
- Catches are ordered most-specific-first; shadowed mappings are compile errors.
- Unmapped exceptions still reach the custom `ExceptionHandler`.
- `try/catch` costs nothing on the success path in PHP; the gain is a simpler error path and
  a generated error contract, not raw speed.

### 8.2 Typed response contracts

```php
#[Get('/{id:int}')]
#[Returns(200, UserDto::class)]
public function show(int $id): array
{
    return $this->users->findOrFail($id);
}

#[Delete('/{id:int}')]
#[Returns(204)]
public function remove(int $id): null
{
    $this->users->remove($id);
    return null;
}
```

The generated serializer checks and orders the declared fields, filters unknown ones and
feeds OpenAPI. It is a contract and safety feature, not a speed feature: mapping a small
array costs slightly more than encoding it directly (MODEL §8.8). `#[Throws]` owns error
shapes, so there is one error-description mechanism.

---

## 9. Configuration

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

## 10. Bootstrap

FPM / built-in server (`public/index.php`):

```php
<?php
declare(strict_types=1);

use App\AppModule;
use Stride\Application;

require dirname(__DIR__) . '/vendor/autoload.php';

Application::create(AppModule::class, root: dirname(__DIR__))->run();
```

Optional native worker mode (needs the native extension and, for multiple
workers, `ext-pcntl`; `server.php`):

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

The same `AppModule`, compiled artifact and controllers are used. The native server
multiplexes HTTP sockets in Rust and streams response chunks incrementally, but PHP
callbacks run serially within each worker to preserve Zend safety. This is a separate
execution model from Swoole/Fiber coroutine concurrency; see sections 16 and 17.

---

## 11. CLI

```bash
vendor/bin/stride build
vendor/bin/stride build --check
vendor/bin/stride build --engine=php
vendor/bin/stride check
vendor/bin/stride routes
vendor/bin/stride routes --json
vendor/bin/stride graph --boot
vendor/bin/stride dev
vendor/bin/stride doctor
```

`stride build` output:

```text
stride 1.0.0
  discovered 34 classes in 18 ms
  checked 3 modules, 4 controllers, 12 routes, 9 providers
  inferred 2 bindings, 11 parameter bindings
  wrote var/cache/stride/app.php          (24.1 kB)
  wrote var/cache/stride/routes.json      (1.9 kB)
  wrote var/cache/stride/manifest.php     (0.7 kB)
  engine: php (native core not loaded)
  built in 42 ms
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
GET     /users               App\Users\UserController::index        q: query<int>, page: query<int=1>   name: users.index
GET     /users/{id:int}      App\Users\UserController::show         id: route<int>                      name: users.show
POST    /users               App\Users\UserController::create       body: CreateUserDto                 name: users.create
GET     /users/me            App\Users\UserController::me           header: X-Api-Key                   middleware: RequireApiKey
```

The binding column is the compiler's inference; explicit attributes show the same way.

---

## 12. What the compiler emits

`var/cache/stride/routes.json`:

```json
{
  "schema": 2,
  "routes": [
    {"id": 1, "method": "GET", "path": "/health", "params": {}},
    {"id": 2, "method": "GET", "path": "/users", "params": {}},
    {"id": 3, "method": "GET", "path": "/users/{id}", "params": {"id": {"type": "int", "optional": false, "hasDefault": false, "default": null}}, "name": "users.show"},
    {"id": 4, "method": "POST", "path": "/users", "params": {}, "name": "users.create"},
    {"id": 5, "method": "GET", "path": "/users/me", "params": {}}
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
use App\Users\EmailAlreadyUsed;
use App\Users\InMemoryUserRepository;
use App\Users\UserController;
use App\Users\UserService;
use Stride\Http\Request;
use Stride\Http\Response;

final class CompiledApp
{
    public const SHOW_USER = 3;
    public const CREATE_USER = 4;

    /** @var array<int, \Closure> per-route middleware pipelines, built once */
    private array $pipelines = [];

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
            self::SHOW_USER => $this->handleShowUser((int) $params['id'], $request),
            self::CREATE_USER => $this->handleCreateUser($request),
            default => throw new \LogicException('unreachable route'),
        };
    }

    private function handleShowUser(int $id, Request $request): Response
    {
        $pipeline = $this->pipelines[self::SHOW_USER] ??= $this->buildShowUserPipeline();

        return $pipeline($id, $request);
    }

    private function buildShowUserPipeline(): \Closure
    {
        return function (int $id, Request $request): Response {
            return Response::json($this->userController->show($id));
        };
    }

    private function handleCreateUser(Request $request): Response
    {
        $dto = $this->createUserValidator->validate($request->json());

        try {
            return $this->userController->create($dto);
        } catch (EmailAlreadyUsed $e) {
            return Response::json(['error' => [
                'code' => 'email_already_used',
                'message' => 'That email is already registered.',
            ]], 409);
        }
    }
}
```

The generated radix tree lives in the same file (or a sibling `routes.php` if size demands):

```php
/** @var array<string, array> */
private const ROUTE_TREE = [
    'GET' => [
        'users' => [
            'me' => ["\0route" => 5],
            "\0@" => ["\0route" => 3],
        ],
        'health' => ["\0route" => 1],
    ],
    'POST' => [
        'users' => ["\0route" => 4],
    ],
];
```

Internal keys are NUL-prefixed (`"\0route"`, `"\0@"`), so a URL segment can
never collide with router metadata. Parameter names, types and defaults live in the route
table, not in the tree.

This is the whole trick. The wiring is plain PHP, generated once, readable in production,
and free of reflection, container lookups and route-count ceilings. The namespace hash is
stable for the project root, so multiple apps can be loaded in one process (useful in
tests); `manifest.php` records the generated FQCN.

Trailing slashes are strict: `/users/` does not match the `/users` route and is a 404.
There is no redirect.


---

## 13. Testing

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

## 14. NestJS to Stride

| NestJS | Stride |
|---|---|
| `@Module({...})` | `#[Module(...)]` |
| `@Controller('users')` | `#[Controller('/users')]` |
| `@Get(':id')` | `#[Get('/{id:int}')]` |
| `@Post()` | `#[Post]` |
| `@Injectable()` | not needed; reachable classes are registered automatically |
| `@Inject(TOKEN)` | interface type + explicit `bindings:` or one-implementation inference |
| `@Body()` | `#[Body]`; inferred on POST/PUT/PATCH for DTO parameters |
| `@Query('page')` | `#[Query] int $page = 1`; inferred for scalars with defaults |
| `@Param('id')` | route param by name; no attribute |
| `@Headers('x-key')` | `#[Header('X-Key')]`; never inferred |
| `@UseGuards()` | `#[Middleware(...)]` |
| `Scope.REQUEST` | `#[Provider(scope: 'request')]` + handler parameter |
| `LazyModule` | `#[Provider(lazy: true)]` |
| `ValidationPipe` + `class-validator` | compiled DTO validator |
| `@nestjs/swagger` | emitted from routes + DTOs; no second annotation layer |
| `main.ts` | `public/index.php` |
| `nest build` | `stride build` |
| `nest start --watch` | `stride dev` |
| `@nestjs/testing` | `Stride\Testing\TestClient` |

The mapping is deliberate, but the execution model is not NestJS's: attributes are read at
build time, not at request time, and inference removes ceremony rather than adding a runtime
container.

---

## 15. What is intentionally absent

- No ORM, query builder or database abstraction in the core. Those are libraries:
  `stride/db` (PDO, schema builder, migrations) and `stride/orm` (entities,
  generated client) ship as optional packages.
- No auth, sessions or CSRF. Auth is middleware; sessions are a later package.
- No templating. Stride is a backend/API framework; return JSON or a `Response`.
- No PSR-7 request/response in the core. Adapters live in `Stride\Packages\Psr7`.
- No file uploads/multipart parsing in 1.0.
- No queue in core. The optional `stride/queue` package provides
  typed jobs and database/in-memory drivers.
  Service scheduling is in core: `#[Every]` methods run through
  `stride schedule:work`; see `docs/SCHEDULING.md`.
  Streaming and SSE are implemented and opt-in (`Response::stream`,
  `::streamFile`, `::sse`); the native worker writes stream chunks incrementally.
- No runtime reflection, no facades, no service locator, no annotations.
- No runtime module registration or dynamic provider graphs.

If an app needs one of these, it should be a package, not core. That keeps the framework
small and the request path honest.

---

## 16. Async I/O: Swoole/OpenSwoole and Amp/Revolt Fiber

Stride's async design keeps handlers in direct style. A controller calls a database or
HTTP method and receives its normal result; it does not expose promises or require
`await` syntax. At runtime, the selected async server and configured adapters determine
whether supported I/O waits can yield to other work.

```php
use Stride\Async\Async;

$services = Async::timeout(1.0, static fn (): array => Async::all([
    'catalog' => static fn (): string => $catalog->lookup($sku),
    'pricing' => static fn (): string => $pricing->quote($sku),
    'inventory' => static fn (): string => $inventory->available($sku),
]));

$squares = Async::map(
    [1, 2, 3, 4],
    static function (int $value): int {
        Async::sleep(0.01);

        return $value * $value;
    },
    concurrency: 2,
);
```

On synchronous PHP-FPM or the built-in server, the same APIs fall back to sequential
execution: the three simulated 30 ms waits take about 90 ms, plus overhead. Under a
compatible coroutine runtime they can overlap, so elapsed time approaches the slowest
wait plus scheduling and response overhead. This is a latency/throughput benefit for
wait-heavy work, not a speedup for CPU-bound PHP.

### Runtime choices

| Runtime | Execution model | Strengths | Costs and constraints |
|---|---|---|---|
| PHP-FPM / sync CLI | Ordinary synchronous calls | Default PHP deployment, broad extension compatibility, strong request isolation | A worker is occupied for the full wait; parallel outbound requests are sequential |
| Swoole/OpenSwoole | Multiple request coroutines on each long-lived worker event loop | Mature hook support; pooled MySQL/PostgreSQL and Redis integrations; configurable worker and task-worker processes | Requires extension and long-lived-worker discipline; blocking calls stall the worker; initialize pooled resources after fork |
| Amp/Revolt Fiber | Cooperative Fibers on one event loop | Async server without Swoole; Amp protocol adapters can provide async SQL/Redis | Current Stride Fiber server uses one worker; requires optional Amp clients; blocking PDO and filesystem I/O remain blocking |
| Stride native HTTP worker | Rust polls/multiplexes sockets; PHP callbacks execute serially per worker | Persistent boot, keep-alive, streaming and multiple worker processes without coroutine API changes | Socket multiplexing is not PHP-handler concurrency; no TLS; worker-local singleton state; extension required |

`server.runtime = auto` selects Swoole/OpenSwoole, then native, then Fiber when
available. Choose explicitly in deployment configuration when a specific operational
model is required. Do not assume that installing an extension makes all libraries
non-blocking: coroutine overlap only occurs through the active runtime's hooks or
compatible async clients.

### Choosing a model

- **Use synchronous FPM** for ordinary CRUD, blocking extensions, shared hosting, or
  when per-request process isolation is more valuable than keeping application state warm.
- **Use Swoole** for I/O-heavy services with supported clients, enough concurrent waits
  to justify a long-running server, and an operational plan for worker lifecycle and
  state isolation.
- **Use Fiber** when the Amp/Revolt ecosystem fits and a single event-loop worker meets
  the deployment target. It can improve wait overlap without Swoole, but it is not an
  automatic adapter for arbitrary blocking PHP libraries.
- **Use the native worker** when persistent boot and socket multiplexing are useful but
  controller code should remain synchronous. Add worker processes for parallel request
  handling; one PHP callback at a time runs in each worker.
- **Offload CPU-heavy work to a task pool**, rather than expecting an event loop to
  parallelize it.

SQLite is a particularly important exception: local file operations block even under
Swoole hooks. Use a network database for non-blocking database I/O or move blocking
work into a task worker.

### What the latest wait benchmark says

On the local PHP 8.4.28 NTS machine, a controlled `Async::sleep(50 ms)` route was tested
at 64 client connections with four server workers. At that load Swoole measured
1,214 req/s, p95 60.59 ms and 37.5 MiB process-tree PSS. FPM measured 78.3 req/s,
p95 827.19 ms and 32.8 MiB; the synchronous native-worker handler measured
71.4 req/s, p95 1,409.01 ms and 27.1 MiB. The approximate 15.5× throughput ratio
between Swoole and FPM applies only to this synthetic wait-overlap scenario. It is
not a forecast for a database, a CPU-bound endpoint, another machine, or a differently
sized pool. All three had zero reported errors in this run. Full methodology and
percentiles: [`bench/results/2027-01-02-async-final-bench.md`](../bench/results/2027-01-02-async-final-bench.md).

The result illustrates the design trade-off: async workers can serve other requests
while supported I/O waits, increasing throughput and keeping latency close to the wait
duration. They also retain process state and consume memory for the runtime, pools and
coroutines. FPM's process-per-request model is simpler and often adequate when
concurrency is modest or request time is dominated by CPU.

For a runnable Swoole example, see [`examples/async/`](../examples/async/README.md);
for the Fiber timer example without Swoole, see [`examples/fiber/`](../examples/fiber/README.md).
Earlier MySQL, PostgreSQL and Redis captures measure actual protocol waits and must not
be confused with the simulated 50 ms timer above.

---

## 17. Parallel tasks: processes, Swoole tasks, true threads and Rust

Async I/O and parallel execution are complementary, not synonyms. Fibers/coroutines
cooperatively share an event loop and are ideal when work spends time waiting. A task
pool runs independent work on other processes or threads, which is appropriate for
CPU-heavy hashing, image processing, or a blocking library call. A task pool cannot
make an unsafe object graph transferable: Stride uses compile-time metadata plus
explicit input/output DTOs to keep the boundary visible.

```php
use Example\Threads\Tasks\HashWorkTask;
use Example\Threads\Tasks\HashWorkInput;
use Stride\Async\ThreadPool;

final class HashController
{
    public function __construct(private readonly ThreadPool $pool) {}

    /** @param list<HashWorkInput> $items */
    public function hash(array $items): array
    {
        // Input keys are retained in the result array.
        return $this->pool->map(HashWorkTask::class, $items);
    }
}
```

`#[ParallelTask]` tasks must be concrete, stateless (no required constructor
dependencies), and use transferable payload/result types such as readonly DTOs.
That makes serialization, object ownership and failure boundaries explicit. `map()`
preserves input keys; `submit()` handles one task. The pool should be shut down by its
owner during application lifecycle teardown.

```php
use Stride\Attributes\ParallelTask;

final readonly class HashInput
{
    public function __construct(public string $label, public string $payload) {}
}

final readonly class HashResult
{
    public function __construct(public string $label, public string $digest) {}
}

#[ParallelTask]
final class HashTask
{
    public function __invoke(HashInput $input): HashResult
    {
        return new HashResult(
            label: $input->label,
            digest: hash('sha256', $input->payload),
        );
    }
}
```

| Backend | Actually uses | Requirements | Pros | Trade-offs |
|---|---|---|---|---|
| `ProcessThreadPool` | Separate PHP processes | PCNTL and Unix socket pairs | Works with ordinary NTS PHP; genuine CPU parallelism across cores | Process and IPC overhead; data must cross a serialized message boundary; no shared mutable PHP heap |
| `SwooleTaskPool` | Swoole task-worker processes | Swoole server configured with task workers | Fits a Swoole deployment; can offload blocking work from coroutine workers | Swoole-specific lifecycle; task serialization and worker capacity still matter |
| `ParallelThreadPool` | PHP OS threads | ZTS PHP and `ext-parallel` | Lower process boundary overhead for supported transferable values | Harder deployment; thread-safe transfer rules; unavailable on standard NTS builds |
| `Stride\Rt\NativePool` | Rust worker threads | Stride native extension | Avoids Zend calls from foreign threads for supported native operations | Narrow API; cannot execute arbitrary PHP task callbacks |

**Naming clarification:** `ThreadPool` is the common contract name, not a claim that every
backend uses threads. `ProcessThreadPool` specifically uses processes. The
`/capabilities` route in [`examples/threads/`](../examples/threads/README.md) reports
which engines are available and whether the selected backend uses true PHP OS threads.

### When parallel work helps

Parallelism helps only when each task is large enough to amortize process/thread setup,
IPC, serialization and scheduling. Tiny jobs can be slower in a pool than inline PHP.
For CPU-bound work, speedup is capped by available cores and Amdahl's law; memory
bandwidth or shared downstream services can become the next bottleneck. For I/O-bound
work, first consider async clients; adding a process pool can increase database
connections and memory without improving throughput.

The local NTS benchmark used 16 independent SHA-256 jobs (25,000 rounds each):
inline work took 287.1 ms, `ProcessThreadPool` with eight workers took 108.2 ms
(about 2.65× faster), and `SwooleTaskPool` took 145.7 ms (about 1.97× faster).
These short measurements depend on task size and host load. ZTS `ext-parallel` and the
Rust `NativePool` were unavailable in that run, so no result is claimed for them.
See the [NTS thread report](../bench/results/2027-01-01-threads-nts.md) and run
[`php bench/threads.php`](../bench/README.md) on the target PHP build.
