<?php

declare(strict_types=1);

namespace Stride\Tests\Compiler;

use Stride\Application;
use Stride\Compiler\CompilationResult;
use Stride\Compiler\Compiler;
use Stride\Testing\TestClient;

use function Stride\Tests\assertDiagnostic;
use function Stride\Tests\assertKey;
use function Stride\Tests\assertNoDiagnostics;
use function Stride\Tests\assertSame;
use function Stride\Tests\buildProject;
use function Stride\Tests\compileProject;
use function Stride\Tests\project;
use function Stride\Tests\test;

function moduleSource(string $arguments = ''): string
{
    return <<<PHP
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module($arguments)]
final class AppModule
{
}
PHP;
}

function controllerSource(string $prefix, string $body, string $extraUse = ''): string
{
    return <<<PHP
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Post;
use Stride\Attributes\Header;
use Stride\Attributes\Body;
use Stride\Attributes\Name;
use Stride\Attributes\Response;
use Stride\Attributes\Throws;
use Stride\Http\HttpException;
$extraUse

#[Controller('$prefix')]
final class C
{
$body
}
PHP;
}

function simpleController(string $method = ''): string
{
    $method = $method === '' ? "#[Get]\n    public function index(): array\n    {\n        return [];\n    }" : $method;

    return controllerSource('/', $method);
}

/**
 * @param array<string, string> $files
 * @param array<string, mixed> $config
 */
function compileFixture(string $name, array $files, array $config = []): CompilationResult
{
    return compileProject(project($name, $files, $config));
}

test('a minimal fixture compiles cleanly', function (): void {
    $result = compileFixture('minimal', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => simpleController(),
    ]);

    assertNoDiagnostics($result);
    assertSame(true, $result->ok());
    assertSame(1, count($result->graph->routes));
});

test('a compiler error does not generate an artifact', function (): void {
    $result = compileFixture('error-no-artifact', [
        'app/AppModule.php' => moduleSource(),
        'app/C.php' => simpleController(),
    ]);

    assertDiagnostic($result, 'controller is not registered');
    assertSame(false, $result->ok());
    assertSame('', $result->appFile);
    assertSame('', $result->routesJson);
});

test('a controller with #[Controller] must be registered in a module', function (): void {
    $result = compileFixture('unregistered-controller', [
        'app/AppModule.php' => moduleSource(),
        'app/C.php' => simpleController(),
    ]);

    assertDiagnostic($result, 'controller is not registered in any module');
});

test('a reachable provider dependency is auto-registered into the consumer module', function (): void {
    $result = compileFixture('missing-provider', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "public function __construct(private Missing \$missing) {}\n\n    #[Get]\n    public function index(): array\n    {\n        return [];\n    }"),
        'app/Missing.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class Missing\n{\n}\n",
    ]);

    assertNoDiagnostics($result);
    assertKey($result->graph->appNamespace . 'Missing', $result->graph->services);
    assertSame($result->graph->appModule, $result->graph->services[$result->graph->appNamespace . 'Missing']->module);
});

test('a scalar dependency without a default is rejected', function (): void {
    $result = compileFixture('scalar-dependency', [
        'app/AppModule.php' => moduleSource('providers: [P::class], controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "public function __construct(private P \$provider) {}\n\n    #[Get]\n    public function index(): array\n    {\n        return [];\n    }"),
        'app/P.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class P\n{\n    public function __construct(private int \$limit) {}\n}\n",
    ]);

    assertDiagnostic($result, 'scalar dependency $limit needs a default');
});

test('a dependency cycle reports the cycle path', function (): void {
    $result = compileFixture('dependency-cycle', [
        'app/AppModule.php' => moduleSource('providers: [A::class, B::class], controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "public function __construct(private A \$a) {}\n\n    #[Get]\n    public function index(): array\n    {\n        return [];\n    }"),
        'app/A.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class A\n{\n    public function __construct(public B \$b) {}\n}\n",
        'app/B.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class B\n{\n    public function __construct(public A \$a) {}\n}\n",
    ]);

    assertDiagnostic($result, 'dependency cycle');
});

test('a provider listed in two modules is rejected', function (): void {
    $result = compileFixture('duplicate-provider', [
        'app/AppModule.php' => moduleSource('imports: [Left::class, Right::class], controllers: [C::class]'),
        'app/Left.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Module;\n\n#[Module(providers: [P::class])]\nfinal class Left\n{\n}\n",
        'app/Right.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Module;\n\n#[Module(providers: [P::class])]\nfinal class Right\n{\n}\n",
        'app/P.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class P\n{\n}\n",
        'app/C.php' => simpleController(),
    ]);

    assertDiagnostic($result, 'provider is registered in more than one module');
});

test('an ambiguous single-implementation binding names both candidates', function (): void {
    $result = compileFixture('ambiguous-binding', [
        'app/AppModule.php' => moduleSource('providers: [A::class, B::class], controllers: [C::class]'),
        'app/I.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\ninterface I\n{\n}\n",
        'app/A.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class A implements I\n{\n}\n",
        'app/B.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class B implements I\n{\n}\n",
        'app/C.php' => controllerSource('/', "public function __construct(private I \$service) {}\n\n    #[Get]\n    public function index(): array\n    {\n        return [];\n    }"),
    ]);

    assertDiagnostic($result, 'ambiguous inferred binding');
    assertDiagnostic($result, 'candidates: ' . $result->graph->appNamespace . 'A, ' . $result->graph->appNamespace . 'B');
});

test('a request-scoped provider cannot be injected into a worker singleton', function (): void {
    $result = compileFixture('request-into-worker', [
        'app/AppModule.php' => moduleSource('providers: [Current::class, Worker::class], controllers: [C::class]'),
        'app/Current.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Provider;\n\n#[Provider(scope: 'request')]\nfinal class Current\n{\n}\n",
        'app/Worker.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class Worker\n{\n    public function __construct(public Current \$current) {}\n}\n",
        'app/C.php' => controllerSource('/', "public function __construct(private Worker \$worker) {}\n\n    #[Get]\n    public function index(): array\n    {\n        return [];\n    }"),
    ]);

    assertDiagnostic($result, 'cannot inject request-scoped');
});

test('a lazy provider cannot be injected into an eager provider', function (): void {
    $result = compileFixture('lazy-into-eager', [
        'app/AppModule.php' => moduleSource('providers: [Lazy::class, Eager::class], controllers: [C::class]'),
        'app/Lazy.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Provider;\n\n#[Provider(lazy: true)]\nfinal class Lazy\n{\n}\n",
        'app/Eager.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class Eager\n{\n    public function __construct(public Lazy \$lazy) {}\n}\n",
        'app/C.php' => controllerSource('/', "public function __construct(private Eager \$eager) {}\n\n    #[Get]\n    public function index(): array\n    {\n        return [];\n    }"),
    ]);

    assertDiagnostic($result, 'lazy provider');
    assertDiagnostic($result, 'cannot be injected into eager provider');
});

test('auto_lazy marks handler-only providers lazy and keeps core providers eager', function (): void {
    $files = [
        'app/AppModule.php' => moduleSource('providers: [Counter::class, CoreSvc::class, Mw::class], controllers: [C::class]'),
        'app/Counter.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Provider;\n\n#[Provider]\nfinal class Counter\n{\n    public function __construct(private CoreSvc \$core) {}\n\n    public function value(): string\n    {\n        return \$this->core->name();\n    }\n}\n",
        'app/CoreSvc.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Provider;\n\n#[Provider]\nfinal class CoreSvc\n{\n    public function name(): string\n    {\n        return 'core';\n    }\n}\n",
        'app/Mw.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Http\\MiddlewareInterface;\nuse Stride\\Http\\Request;\nuse Stride\\Http\\Response;\nuse Closure;\n\nfinal class Mw implements MiddlewareInterface\n{\n    public function __construct(private CoreSvc \$core) {}\n\n    public function handle(Request \$request, Closure \$next): Response\n    {\n        return \$next(\$request);\n    }\n}\n",
        'app/C.php' => controllerSource('', "public function __construct(private Counter \$counter) {}\n\n    #[Get]\n    public function index(): array\n    {\n        return ['v' => \$this->counter->value()];\n    }"),
    ];

    $off = compileFixture('auto-lazy-off', $files);
    assertNoDiagnostics($off);
    foreach ($off->graph->services as $service) {
        if (str_ends_with($service->class, 'Counter')) {
            assertSame(false, $service->lazy, 'auto_lazy is off by default');
        }
    }

    $on = compileFixture('auto-lazy-on', $files, ['providers' => ['auto_lazy' => true]]);
    assertNoDiagnostics($on);
    foreach ($on->graph->services as $service) {
        if (str_ends_with($service->class, 'Counter')) {
            assertSame(true, $service->lazy);
            assertSame(true, $service->autoLazy);
        }
        if (str_ends_with($service->class, 'CoreSvc')) {
            // Mw (not handler-reachable) also consumes it, so it stays eager
            assertSame(false, $service->lazy);
        }
    }

    // with Mw mounted as global middleware CoreSvc is a core root dependency
    // and stays eager even though handler code reaches it through Counter
    $mounted = compileFixture('auto-lazy-core', $files, [
        'providers' => ['auto_lazy' => true],
        'middleware' => ['{{NS}}\\Mw'],
    ]);
    assertNoDiagnostics($mounted);
    foreach ($mounted->graph->services as $service) {
        if (str_ends_with($service->class, 'Counter')) {
            assertSame(true, $service->lazy);
        }
        if (str_ends_with($service->class, 'CoreSvc')) {
            assertSame(false, $service->lazy, 'core dependencies stay eager');
        }
    }
});

test('lazy_proxy allows an interface lazy provider in an eager provider only when enabled', function (): void {
    $files = [
        'app/AppModule.php' => moduleSource('providers: [LazyGreeter::class, Eager::class], bindings: [Greeter::class => LazyGreeter::class], controllers: [C::class]'),
        'app/Greeter.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\ninterface Greeter\n{\n    public function greet(string \$name = 'world'): string;\n}\n",
        'app/LazyGreeter.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Provider;\n\n#[Provider(lazy: true)]\nfinal class LazyGreeter implements Greeter\n{\n    public function greet(string \$name = 'world'): string\n    {\n        return 'hello ' . \$name;\n    }\n}\n",
        'app/Eager.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class Eager\n{\n    public function __construct(public Greeter \$greeter) {}\n}\n",
        'app/C.php' => controllerSource('/', "public function __construct(private Eager \$eager) {}\n\n    #[Get]\n    public function index(): array\n    {\n        return ['v' => \$this->eager->greeter->greet()];\n    }"),
    ];

    $off = compileFixture('lazy-proxy-off', $files);
    assertDiagnostic($off, 'cannot be injected into eager provider');

    $on = compileFixture('lazy-proxy-on', $files, ['providers' => ['lazy_proxy' => true]]);
    assertNoDiagnostics($on);
    foreach ($on->graph->services as $service) {
        if (str_ends_with($service->class, 'Eager')) {
            assertSame(true, $service->dependencies[0]->proxy);
        }
    }
});

test('lazy_proxy does not help concrete types or static interface methods', function (): void {
    $concrete = compileFixture('lazy-proxy-concrete', [
        'app/AppModule.php' => moduleSource('providers: [Lazy::class, Eager::class], controllers: [C::class]'),
        'app/Lazy.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Provider;\n\n#[Provider(lazy: true)]\nfinal class Lazy\n{\n}\n",
        'app/Eager.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class Eager\n{\n    public function __construct(public Lazy \$lazy) {}\n}\n",
        'app/C.php' => controllerSource('/', "public function __construct(private Eager \$eager) {}\n\n    #[Get]\n    public function index(): array\n    {\n        return [];\n    }"),
    ], ['providers' => ['lazy_proxy' => true]]);
    assertDiagnostic($concrete, 'cannot be injected into eager provider');

    $static = compileFixture('lazy-proxy-static', [
        'app/AppModule.php' => moduleSource('providers: [LazyGreeter::class, Eager::class], bindings: [Greeter::class => LazyGreeter::class], controllers: [C::class]'),
        'app/Greeter.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\ninterface Greeter\n{\n    public static function make(): Greeter;\n\n    public function greet(): string;\n}\n",
        'app/LazyGreeter.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Provider;\n\n#[Provider(lazy: true)]\nfinal class LazyGreeter implements Greeter\n{\n    public static function make(): Greeter\n    {\n        return new self();\n    }\n\n    public function greet(): string\n    {\n        return 'hi';\n    }\n}\n",
        'app/Eager.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class Eager\n{\n    public function __construct(public Greeter \$greeter) {}\n}\n",
        'app/C.php' => controllerSource('/', "public function __construct(private Eager \$eager) {}\n\n    #[Get]\n    public function index(): array\n    {\n        return [];\n    }"),
    ], ['providers' => ['lazy_proxy' => true]]);
    assertDiagnostic($static, 'lazy proxy cannot forward static method');
});

test('RequestLifecycle requires a request-scoped provider', function (): void {
    $result = compileFixture('lifecycle-worker', [
        'app/AppModule.php' => moduleSource('providers: [Bad::class], controllers: [C::class]'),
        'app/Bad.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Provider;\nuse Stride\\Http\\Request;\nuse Stride\\Http\\RequestLifecycle;\n\n#[Provider]\nfinal class Bad implements RequestLifecycle\n{\n    public function onRequest(Request \$request): void\n    {\n    }\n}\n",
        'app/C.php' => simpleController(),
    ]);

    assertDiagnostic($result, 'RequestLifecycle may only be implemented by request-scoped');
});

test('request-scoped providers may feed route middleware but not global middleware', function (): void {
    $files = [
        'app/AppModule.php' => moduleSource('providers: [Who::class, Mw::class], controllers: [C::class]'),
        'app/Who.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Provider;\n\n#[Provider(scope: 'request')]\nfinal class Who\n{\n    public function id(): int\n    {\n        return 1;\n    }\n}\n",
        'app/Mw.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Http\\MiddlewareInterface;\nuse Stride\\Http\\Request;\nuse Stride\\Http\\Response;\nuse Closure;\n\nfinal class Mw implements MiddlewareInterface\n{\n    public function __construct(private Who \$who) {}\n\n    public function handle(Request \$request, Closure \$next): Response\n    {\n        return \$next(\$request);\n    }\n}\n",
        'app/C.php' => controllerSource('/', "#[Get]\n    #[Middleware(Mw::class)]\n    public function index(Who \$who): array\n    {\n        return ['id' => \$who->id()];\n    }", "use Stride\\Attributes\\Middleware;\n"),
    ];

    $routeScoped = compileFixture('route-mw-request-scope', $files);
    assertNoDiagnostics($routeScoped);

    $global = compileFixture('global-mw-request-scope', $files, ['middleware' => ['{{NS}}\\Mw']]);
    assertDiagnostic($global, 'cannot inject request-scoped');
});

test('binding to a class that does not implement the interface is rejected', function (): void {
    $result = compileFixture('bad-binding', [
        'app/AppModule.php' => moduleSource('providers: [P::class], bindings: [I::class => P::class], controllers: [C::class]'),
        'app/I.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\ninterface I\n{\n}\n",
        'app/P.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class P\n{\n}\n",
        'app/C.php' => simpleController(),
    ]);

    assertDiagnostic($result, 'does not implement');
});

test('the same method and shape is a route conflict', function (): void {
    $result = compileFixture('route-conflict', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get('/users/{id}')]\n    public function one(int \$id): array\n    {\n        return [];\n    }\n\n    #[Get('/users/{name}')]\n    public function two(string \$name): array\n    {\n        return [];\n    }"),
    ]);

    assertDiagnostic($result, 'route conflict');
});

test('an optional route claims its parent path', function (): void {
    $result = compileFixture('optional-conflict', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get('/users')]\n    public function index(): array\n    {\n        return [];\n    }\n\n    #[Get('/users/{page:int?}')]\n    public function page(int \$page = 1): array\n    {\n        return [];\n    }"),
    ]);

    assertDiagnostic($result, 'optional');
    assertDiagnostic($result, 'also matches');
});

test('duplicate route names are rejected', function (): void {
    $result = compileFixture('duplicate-name', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get('/one')]\n    #[Name('same')]\n    public function one(): array\n    {\n        return [];\n    }\n\n    #[Get('/two')]\n    #[Name('same')]\n    public function two(): array\n    {\n        return [];\n    }"),
    ]);

    assertDiagnostic($result, 'duplicate route name');
});

test('two body parameters are rejected', function (): void {
    $result = compileFixture('two-bodies', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Post]\n    public function create(#[Body] Dto \$a, #[Body] Dto \$b): array\n    {\n        return [];\n    }"),
        'app/Dto.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal readonly class Dto\n{\n    public function __construct(public string \$name) {}\n}\n",
    ]);

    assertDiagnostic($result, 'more than one body parameter');
});

test('a header binding must be a string', function (): void {
    $result = compileFixture('bad-header', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get]\n    public function index(#[Header('x-id')] int \$id): array\n    {\n        return [];\n    }"),
    ]);

    assertDiagnostic($result, '#[Header] parameter $id must be string');
});

test('a validation rule must match the property type', function (): void {
    $result = compileFixture('bad-rule', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Post]\n    public function create(#[Body] Dto \$dto): array\n    {\n        return [];\n    }"),
        'app/Dto.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Validation\\Attributes\\Min;\n\nfinal readonly class Dto\n{\n    public function __construct(#[Min(1)] public string \$name) {}\n}\n",
    ]);

    assertDiagnostic($result, 'Min requires an int or float property');
});

test('#[Throws] mappings are ordered most-specific first', function (): void {
    $result = compileFixture('throws-order', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get]\n    #[Throws(HttpException::class, 500)]\n    #[Throws(SpecificError::class, 400)]\n    public function index(): array\n    {\n        return [];\n    }"),
        'app/SpecificError.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Http\\HttpException;\n\nfinal class SpecificError extends HttpException\n{\n}\n",
    ]);

    assertDiagnostic($result, 'is unreachable after');
});

test('an invalid response status is rejected', function (): void {
    $result = compileFixture('bad-response-status', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get]\n    #[Response(999)]\n    public function index(): array\n    {\n        return [];\n    }"),
    ]);

    assertDiagnostic($result, 'response status must be between 100 and 599');
});

test('middleware must implement MiddlewareInterface', function (): void {
    $result = compileFixture('bad-middleware', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/Bad.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class Bad\n{\n}\n",
        'app/C.php' => simpleController(),
    ], ['middleware' => ['{{NS}}\\Bad']]);

    assertDiagnostic($result, 'middleware must implement MiddlewareInterface');
});

test('an exception handler must implement ExceptionHandler', function (): void {
    $result = compileFixture('bad-handler', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => simpleController(),
        'app/Bad.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class Bad\n{\n}\n",
    ], ['exception_handler' => '{{NS}}\\Bad']);

    assertDiagnostic($result, 'exception handler must implement ExceptionHandler');
});

test('a class in the wrong psr-4 path is reported', function (): void {
    $result = compileFixture('wrong-psr4', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => simpleController(),
        'app/Wrong.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class Right\n{\n}\n",
    ]);

    assertDiagnostic($result, 'does not match its PSR-4 path');
});

test('more than one route verb on a method is rejected', function (): void {
    $result = compileFixture('two-verbs', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get('/a')]\n    #[Post('/a')]\n    public function index(): array\n    {\n        return [];\n    }"),
    ]);

    assertDiagnostic($result, 'more than one route verb');
});

test('a response shape must match the declared return type', function (): void {
    $result = compileFixture('response-scalar', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get]\n    #[Response(200, Dto::class)]\n    public function index(): string\n    {\n        return '';\n    }"),
        'app/Dto.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal readonly class Dto\n{\n    public function __construct(public int \$id) {}\n}\n",
    ]);

    assertDiagnostic($result, 'response shape');
    assertDiagnostic($result, 'incompatible with declared return type string');
});

test('a bodyless response cannot declare a shape or a body', function (): void {
    $result = compileFixture('response-bodyless', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get('/one')]\n    #[Response(204, Dto::class)]\n    public function one(): null\n    {\n        return null;\n    }\n\n    #[Get('/two')]\n    #[Response(204)]\n    public function two(): array\n    {\n        return [];\n    }\n\n    #[Get('/three')]\n    #[Response(204, contentType: 'application/json')]\n    public function three(): null\n    {\n        return null;\n    }"),
        'app/Dto.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal readonly class Dto\n{\n    public function __construct(public int \$id) {}\n}\n",
    ]);

    assertDiagnostic($result, 'cannot declare a response shape');
    assertDiagnostic($result, 'has no body but the handler declares array');
    assertDiagnostic($result, 'cannot declare a content type');
});

test('an array return type is accepted for a response shape and explicit Response', function (): void {
    $result = compileFixture('response-compatible', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get('/one')]\n    #[Response(200, Dto::class)]\n    public function one(): array\n    {\n        return [];\n    }\n\n    #[Get('/two')]\n    #[Response(200, Dto::class)]\n    public function two(): \\Stride\\Http\\Response\n    {\n        return \\Stride\\Http\\Response::json([]);\n    }"),
        'app/Dto.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal readonly class Dto\n{\n    public function __construct(public int \$id) {}\n}\n",
    ]);

    assertNoDiagnostics($result);
});

test('literal Urls::to calls are checked against route names and parameters', function (): void {
    $result = compileFixture('url-unknown', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get('/users/{id:int}')]\n    #[Name('users.show')]\n    public function show(int \$id): array\n    {\n        return [];\n    }"),
        'app/Linker.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Http\\Urls;\n\nfinal class Linker\n{\n    public function __construct(private readonly Urls \$urls) {}\n\n    public function missing(): string\n    {\n        return \$this->urls->to('users.missing');\n    }\n}\n",
    ]);

    assertDiagnostic($result, "unknown route name 'users.missing'");
});

test('literal Urls::to calls must include required and only known parameters', function (): void {
    $result = compileFixture('url-parameters', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get('/users/{id:int}/{tab?}')]\n    #[Name('users.show')]\n    public function show(int \$id, string \$tab = 'profile'): array\n    {\n        return [];\n    }"),
        'app/Linker.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Http\\Urls;\n\nfinal class Linker\n{\n    public function __construct(private readonly Urls \$urls) {}\n\n    public function one(): string\n    {\n        return \$this->urls->to('users.show');\n    }\n\n    public function two(): string\n    {\n        return \$this->urls->to('users.show', ['tab' => 'posts']);\n    }\n\n    public function three(): string\n    {\n        return \$this->urls->to('users.show', ['id' => 1, 'extra' => 2]);\n    }\n}\n",
    ]);

    assertDiagnostic($result, 'missing required parameters');
    assertDiagnostic($result, "missing required parameter 'id'");
    assertDiagnostic($result, "unknown parameter 'extra'");
});

test('dynamic Urls::to parameter arrays are checked at runtime, not build time', function (): void {
    $result = compileFixture('url-dynamic', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get('/users/{id:int}')]\n    #[Name('users.show')]\n    public function show(int \$id): array\n    {\n        return [];\n    }"),
        'app/Linker.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Http\\Urls;\n\nfinal class Linker\n{\n    public function __construct(private readonly Urls \$urls) {}\n\n    /** @param array<string, mixed> \$params */\n    public function variable(array \$params): string\n    {\n        return \$this->urls->to('users.show', \$params);\n    }\n\n    /** @param array<string, mixed> \$params */\n    public function spread(array \$params): string\n    {\n        return \$this->urls->to('users.show', [...\$params]);\n    }\n\n    public function merged(): string\n    {\n        return \$this->urls->to('users.show', \$this->params() + ['id' => 1]);\n    }\n\n    /** @return array<string, mixed> */\n    private function params(): array\n    {\n        return [];\n    }\n}\n",
    ]);

    assertNoDiagnostics($result);
});

test('an unexported provider cannot be injected across modules', function (): void {
    $result = compileFixture('unexported-provider', [
        'app/AppModule.php' => moduleSource('imports: [Left::class, Right::class]'),
        'app/Left.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Module;\n\n#[Module(providers: [P::class])]\nfinal class Left\n{\n}\n",
        'app/Right.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Module;\n\n#[Module(imports: [Left::class], controllers: [C::class])]\nfinal class Right\n{\n}\n",
        'app/P.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class P\n{\n}\n",
        'app/C.php' => controllerSource('/', "public function __construct(private P \$provider) {}\n\n    #[Get]\n    public function index(): array\n    {\n        return [];\n    }"),
    ]);

    assertDiagnostic($result, 'cannot inject');
    assertDiagnostic($result, 'export the provider and import the module');
});

test('an exported provider can be injected across modules', function (): void {
    $result = compileFixture('exported-provider', [
        'app/AppModule.php' => moduleSource('imports: [Left::class, Right::class]'),
        'app/Left.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Module;\n\n#[Module(providers: [P::class], exports: [P::class])]\nfinal class Left\n{\n}\n",
        'app/Right.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Module;\n\n#[Module(imports: [Left::class], controllers: [C::class])]\nfinal class Right\n{\n}\n",
        'app/P.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class P\n{\n}\n",
        'app/C.php' => controllerSource('/', "public function __construct(private P \$provider) {}\n\n    #[Get]\n    public function index(): array\n    {\n        return [];\n    }"),
    ]);

    assertNoDiagnostics($result);
});

test('convention routing is opt-in per controller', function (): void {
    $result = compileFixture('convention-routing', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Controller;\n\n#[Controller('/things', inferRoutes: true)]\nfinal class C\n{\n    public function index(): array\n    {\n        return [];\n    }\n\n    public function show(int \$id): array\n    {\n        return ['id' => \$id];\n    }\n}\n",
    ]);

    assertNoDiagnostics($result);
    assertSame(2, count($result->graph->routes));
    assertSame('/things/{id:int}', $result->graph->routes[1]->path);
});

test('a reachable provider dependency is auto-registered without opt-in', function (): void {
    $result = compileFixture('auto-register', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "public function __construct(private Service \$service) {}\n\n    #[Get]\n    public function index(): array\n    {\n        return [];\n    }"),
        'app/Service.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class Service\n{\n}\n",
    ]);

    assertNoDiagnostics($result);
    assertKey($result->graph->appNamespace . 'Service', $result->graph->services);
});

test('in values must match the property type', function (): void {
    $result = compileFixture('bad-in', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Post]\n    public function create(#[Body] Dto \$dto): array\n    {\n        return [];\n    }"),
        'app/Dto.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Validation\\Attributes\\In;\n\nfinal readonly class Dto\n{\n    public function __construct(#[In(['a', 'b'])] public int \$id) {}\n}\n",
    ]);

    assertDiagnostic($result, 'In values must match the int property type');
});

test('#[Nullable] requires a nullable type and defaults must match', function (): void {
    $result = compileFixture('bad-nullable', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Post]\n    public function create(#[Body] Dto \$dto): array\n    {\n        return [];\n    }"),
        'app/Dto.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Validation\\Attributes\\Nullable;\n\nfinal readonly class Dto\n{\n    public function __construct(#[Nullable] public string \$name) {}\n}\n",
    ]);

    assertDiagnostic($result, '#[Nullable] requires a nullable property type');

});

test('a static route declared after its dynamic sibling is not a conflict', function (): void {
    [$root, $result] = buildProject('reverse-static', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get('/users/{id:int}')]\n    public function show(int \$id): array\n    {\n        return ['id' => \$id];\n    }\n\n    #[Get('/users/me')]\n    public function me(): array\n    {\n        return ['ok' => true];\n    }"),
    ]);

    assertNoDiagnostics($result);
    $client = new TestClient(Application::create($result->graph->appModule, root: $root));
    assertSame(200, $client->get('/users/me')->status);
    assertSame(['ok' => true], json_decode($client->get('/users/me')->body, true));
});

test('#[Throws] suggestions flag unmapped thrown exceptions', function (): void {
    $result = compileFixture('throw-suggestion', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get]\n    public function index(): array\n    {\n        throw new \\RuntimeException('boom');\n    }"),
    ]);

    assertDiagnostic($result, 'unmapped exception thrown: RuntimeException');
    assertDiagnostic($result, 'add #[Throws(RuntimeException::class, status)]');
});

test('#[Throws] suggestions skip mapped and framework exceptions', function (): void {
    $result = compileFixture('throw-mapped', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/Boom.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal class Boom extends \\RuntimeException {}\n",
        'app/C.php' => controllerSource('/', "#[Get('one')]\n    #[Throws(Boom::class, 409)]\n    public function one(): array\n    {\n        throw new Boom('boom');\n    }\n\n    #[Get('two')]\n    public function two(): array\n    {\n        throw new HttpException(400, 'bad');\n    }"),
    ]);

    assertNoDiagnostics($result);
});

test('matching falls back from a static dead end to a param sibling', function (): void {
    [$root, $result] = buildProject('router-fallback', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get('/users/me/profile')]\n    public function meProfile(): array\n    {\n        return ['route' => 'me-profile'];\n    }\n\n    #[Get('/users/{id}/posts')]\n    public function posts(string \$id): array\n    {\n        return ['route' => 'posts', 'id' => \$id];\n    }\n\n    #[Get('/a/static/{x:int}')]\n    public function typed(int \$x): array\n    {\n        return ['route' => 'typed', 'x' => \$x];\n    }\n\n    #[Get('/a/{y}/z')]\n    public function loose(string \$y): array\n    {\n        return ['route' => 'loose', 'y' => \$y];\n    }"),
    ]);

    assertNoDiagnostics($result);
    $client = new TestClient(Application::create($result->graph->appModule, root: $root));

    assertSame(['route' => 'me-profile'], json_decode($client->get('/users/me/profile')->body, true));
    assertSame(['route' => 'posts', 'id' => 'me'], json_decode($client->get('/users/me/posts')->body, true));
    assertSame(['route' => 'posts', 'id' => '42'], json_decode($client->get('/users/42/posts')->body, true));
    assertSame(['route' => 'typed', 'x' => 9], json_decode($client->get('/a/static/9')->body, true));
    assertSame(['route' => 'loose', 'y' => 'static'], json_decode($client->get('/a/static/z')->body, true));
    assertSame(404, $client->get('/users/me/nope')->status);
});

test('an optional route parameter needs a nullable or defaulted handler parameter', function (): void {
    $result = compileFixture('optional-route-handler', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get('/users/{page:int?}')]\n    public function page(int \$page): array\n    {\n        return [];\n    }"),
    ]);

    assertDiagnostic($result, 'optional route parameter {page} needs a nullable or defaulted handler parameter $page');
});

test('a negative cache max-age is rejected', function (): void {
    $result = compileFixture('negative-cache', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get]\n    #[Cache(maxAge: -5)]\n    public function index(): array\n    {\n        return [];\n    }", "use Stride\\Attributes\\Cache;\n"),
    ]);

    assertDiagnostic($result, '#[Cache] maxAge must not be negative');
});

test('combining body query and header attributes is rejected', function (): void {
    $result = compileFixture('combined-binding-attrs', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Post]\n    public function create(#[Body] #[Query] Dto \$dto): array\n    {\n        return [];\n    }", "use Stride\\Attributes\\Query;\n"),
        'app/Dto.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nfinal readonly class Dto\n{\n    public function __construct(public string \$name) {}\n}\n",
    ]);

    assertDiagnostic($result, 'cannot combine #[Body], #[Query] and #[Header]');
});

test('a 204 handler may declare a Response return type', function (): void {
    $result = compileFixture('204-response-return', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Post]\n    #[Response(204)]\n    public function create(): \\Stride\\Http\\Response\n    {\n        return \\Stride\\Http\\Response::empty(204);\n    }"),
    ]);

    assertNoDiagnostics($result);
});

test('one compiler instance can compile the same project twice', function (): void {
    $root = project('compiler-reuse', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => simpleController(),
    ]);
    $compiler = new Compiler($root, require $root . '/config/app.php');

    assertSame(true, $compiler->compile()->ok());
    $second = $compiler->compile();
    assertSame(true, $second->ok());
    assertSame($second->appFile, $compiler->compile()->appFile);
});

test('a syntax error in a source file is a diagnostic not a crash', function (): void {
    $result = compileFixture('syntax-error', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Controller;\n\n#[Controller('')]\nfinal class C\n{\n    public function index( { }\n}\n",
    ]);

    assertDiagnostic($result, 'cannot be autoloaded');
});

test('an int-backed enum binds from an int route segment at runtime', function (): void {
    [$root, $result] = buildProject('int-enum-route', [
        'app/AppModule.php' => moduleSource('controllers: [C::class]'),
        'app/C.php' => controllerSource('/', "#[Get('/status/{s:int}')]\n    public function status(IntStatus \$s): array\n    {\n        return ['s' => \$s->value];\n    }"),
        'app/IntStatus.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nenum IntStatus: int\n{\n    case One = 1;\n}\n",
    ]);

    assertNoDiagnostics($result);
    $client = new TestClient(Application::create($result->graph->appModule, root: $root));
    assertSame(['s' => 1], json_decode($client->get('/status/1')->body, true));
    assertSame(404, $client->get('/status/2')->status);
    assertSame(404, $client->get('/status/nope')->status);
});
