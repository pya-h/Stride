<?php

declare(strict_types=1);

namespace Stride\Tests\Integration;

use Stride\Application;
use Stride\Testing\TestClient;

use function Stride\Tests\assertSame;
use function Stride\Tests\buildProject;
use function Stride\Tests\test;

test('auto_lazy providers are not constructed at boot', function (): void {
    [$root, $result] = buildProject('auto-lazy-runtime', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(providers: [Counter::class], controllers: [C::class, StateC::class])]
final class AppModule
{
}
PHP,
        'app/Counter.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Provider;

#[Provider]
final class Counter
{
    public static int $builds = 0;

    public function __construct()
    {
        self::$builds++;
    }

    public function value(): string
    {
        return 'counted';
    }
}
PHP,
        'app/StateC.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('')]
final class StateC
{
    #[Get('/state')]
    public function state(): array
    {
        return ['builds' => Counter::$builds];
    }
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('')]
final class C
{
    public function __construct(private readonly Counter $counter) {}

    #[Get('/x')]
    public function x(): array
    {
        return ['v' => $this->counter->value(), 'builds' => Counter::$builds];
    }
}
PHP,
    ], ['providers' => ['auto_lazy' => true]]);

    $client = new TestClient(Application::create($result->graph->appModule, root: $root));
    assertSame(['builds' => 0], json_decode($client->get('/state')->body, true), 'auto-lazy provider must not build at boot');
    assertSame(['v' => 'counted', 'builds' => 1], json_decode($client->get('/x')->body, true));
    assertSame(['v' => 'counted', 'builds' => 1], json_decode($client->get('/x')->body, true), 'constructed once per worker');
});

test('lazy proxies defer construction and forward calls faithfully', function (): void {
    [$root, $result] = buildProject('lazy-proxy-runtime', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(
    providers: [LazyGreeter::class, Eager::class],
    bindings: [Greeter::class => LazyGreeter::class],
    controllers: [C::class],
)]
final class AppModule
{
}
PHP,
        'app/Greeter.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

interface Greeter
{
    public function greet(string $name = 'world'): string;

    public function join(string ...$parts): string;
}
PHP,
        'app/LazyGreeter.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Provider;

#[Provider(lazy: true)]
final class LazyGreeter implements Greeter
{
    public static int $builds = 0;

    public function __construct()
    {
        self::$builds++;
    }

    public function greet(string $name = 'world'): string
    {
        return 'hello ' . $name;
    }

    public function join(string ...$parts): string
    {
        return implode(',', $parts);
    }
}
PHP,
        'app/Eager.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Provider;

#[Provider]
final class Eager
{
    public function __construct(private readonly Greeter $greeter) {}

    public function hello(): string
    {
        return $this->greeter->greet();
    }

    public function joinAll(string $part): string
    {
        return $this->greeter->join($part, $part);
    }
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('')]
final class C
{
    public function __construct(private readonly Eager $eager) {}

    #[Get('/state')]
    public function state(): array
    {
        return ['builds' => LazyGreeter::$builds];
    }

    #[Get('/hello')]
    public function hello(): array
    {
        return ['v' => $this->eager->hello()];
    }

    #[Get('/join')]
    public function join(string $p = 'x'): array
    {
        return ['v' => $this->eager->joinAll($p)];
    }
}
PHP,
    ], ['providers' => ['lazy_proxy' => true]]);

    $client = new TestClient(Application::create($result->graph->appModule, root: $root));
    assertSame(['builds' => 0], json_decode($client->get('/state')->body, true), 'proxy must not build the real provider at boot');
    assertSame(['v' => 'hello world'], json_decode($client->get('/hello')->body, true), 'interface defaults must forward');
    assertSame(['builds' => 1], json_decode($client->get('/state')->body, true));
    assertSame(['v' => 'ab,ab'], json_decode($client->get('/join?p=ab')->body, true), 'variadic calls must forward');
    assertSame(['builds' => 1], json_decode($client->get('/state')->body, true), 'real provider is built once');
});
