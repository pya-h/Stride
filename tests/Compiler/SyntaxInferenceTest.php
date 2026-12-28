<?php

declare(strict_types=1);

namespace Stride\Tests\Compiler;

use function Stride\Tests\assertDiagnostic;
use function Stride\Tests\assertFalse;
use function Stride\Tests\assertKey;
use function Stride\Tests\assertNoDiagnostics;
use function Stride\Tests\assertSame;
use function Stride\Tests\compileProject;
use function Stride\Tests\project;
use function Stride\Tests\test;

test('auto route names derive from the controller prefix and handler', function (): void {
    $root = project('auto-route-names', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(controllers: [C::class])]
final class AppModule
{
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('/api')]
final class C
{
    #[Get('/one')]
    public function one(): array
    {
        return [];
    }

    #[Get('/two/{id:int}')]
    public function two(int $id): array
    {
        return ['id' => $id];
    }
}
PHP,
    ]);

    $result = compileProject($root);
    assertNoDiagnostics($result);
    assertSame('api.one', $result->graph->routes[0]->name);
    assertSame('api.two', $result->graph->routes[1]->name);
});

test('an explicit route name may collide with an automatic name', function (): void {
    $root = project('route-name-collision', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(controllers: [C::class])]
final class AppModule
{
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Name;

#[Controller('/api')]
final class C
{
    #[Get('/one')]
    #[Name('api.two')]
    public function one(): array
    {
        return [];
    }

    #[Get('/two')]
    public function two(): array
    {
        return [];
    }
}
PHP,
    ]);

    $result = compileProject($root);
    assertDiagnostic($result, 'duplicate route name');
});

test('a handler returning a DTO gets an inferred 200 contract', function (): void {
    $root = project('dto-return-inference', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(controllers: [C::class])]
final class AppModule
{
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('/')]
final class C
{
    #[Get('/one')]
    public function one(): Dto
    {
        return new Dto(1);
    }
}
PHP,
        'app/Dto.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

final readonly class Dto
{
    public function __construct(public int $id)
    {
    }
}
PHP,
    ]);

    $result = compileProject($root);
    assertNoDiagnostics($result);
    $route = $result->graph->routes[0];
    assertSame(200, $route->response?->status);
    assertSame($result->graph->appNamespace . 'Dto', $route->response?->shape);
    assertSame(true, $route->response?->inferred);
});

test('#[Returns(201)] with a DTO return keeps the inferred shape', function (): void {
    $root = project('returns-201-dto', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(controllers: [C::class])]
final class AppModule
{
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Returns;

#[Controller('/')]
final class C
{
    #[Get('/created')]
    #[Returns(201)]
    public function created(): Dto
    {
        return new Dto(1);
    }
}
PHP,
        'app/Dto.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

final readonly class Dto
{
    public function __construct(public int $id)
    {
    }
}
PHP,
    ]);

    $result = compileProject($root);
    assertNoDiagnostics($result);
    $route = $result->graph->routes[0];
    assertSame(201, $route->response?->status);
    assertSame($result->graph->appNamespace . 'Dto', $route->response?->shape);
    assertSame(true, $route->response?->inferred);
});

test('declaring both #[Returns] and #[Response] is rejected', function (): void {
    $root = project('both-response-attributes', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(controllers: [C::class])]
final class AppModule
{
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Response;
use Stride\Attributes\Returns;

#[Controller('/')]
final class C
{
    #[Get('/both')]
    #[Response(200)]
    #[Returns(200)]
    public function both(): array
    {
        return [];
    }
}
PHP,
    ]);

    $result = compileProject($root);
    assertDiagnostic($result, 'route handler declares both #[Returns] and #[Response]');
});

test('a bodyless #[Returns(204)] must not infer a shape', function (): void {
    $root = project('bodyless-returns', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(controllers: [C::class])]
final class AppModule
{
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Returns;

#[Controller('/')]
final class C
{
    #[Get('/gone')]
    #[Returns(204)]
    public function gone(): null
    {
        return null;
    }
}
PHP,
    ]);

    $result = compileProject($root);
    assertNoDiagnostics($result);
    $route = $result->graph->routes[0];
    assertSame(204, $route->response?->status);
    assertSame(null, $route->response?->shape);
});

test('an unused discovered class is not registered', function (): void {
    $root = project('unused-class', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(controllers: [C::class])]
final class AppModule
{
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('/')]
final class C
{
    #[Get('/one')]
    public function one(): array
    {
        return [];
    }
}
PHP,
        'app/Unused.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

final class Unused
{
}
PHP,
    ]);

    $result = compileProject($root);
    assertNoDiagnostics($result);
    assertFalse(isset($result->graph->services[$result->graph->appNamespace . 'Unused']));
});

test('a binding implementation is auto-registered', function (): void {
    $root = project('binding-implementation-auto', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(controllers: [C::class], bindings: [I::class => P::class])]
final class AppModule
{
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('/')]
final class C
{
    public function __construct(private I $i)
    {
    }

    #[Get('/one')]
    public function one(): array
    {
        return [];
    }
}
PHP,
        'app/I.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

interface I
{
}
PHP,
        'app/P.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

final class P implements I
{
}
PHP,
    ]);

    $result = compileProject($root);
    assertNoDiagnostics($result);
    assertKey($result->graph->appNamespace . 'P', $result->graph->services);
});

test('a request-scoped provider used by a handler parameter is auto-registered', function (): void {
    $root = project('request-provider-auto', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(controllers: [C::class])]
final class AppModule
{
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('/')]
final class C
{
    #[Get('/one')]
    public function one(Current $current): array
    {
        return ['id' => $current->id()];
    }
}
PHP,
        'app/Current.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Provider;

#[Provider(scope: 'request')]
final class Current
{
    public function id(): int
    {
        return 1;
    }
}
PHP,
    ]);

    $result = compileProject($root);
    assertNoDiagnostics($result);
    assertKey($result->graph->appNamespace . 'Current', $result->graph->services);
    assertSame('request', $result->graph->services[$result->graph->appNamespace . 'Current']->scope);
});
