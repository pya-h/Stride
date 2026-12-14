<?php

declare(strict_types=1);

namespace Stride\Tests\Integration;

use Stride\Application;
use Stride\Testing\TestClient;

use function Stride\Tests\assertSame;
use function Stride\Tests\buildProject;
use function Stride\Tests\test;

test('request lifecycle hooks run and route middleware shares the handler scope', function (): void {
    [$root, $result] = buildProject('request-lifecycle', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(providers: [Who::class, WhoMiddleware::class], controllers: [C::class])]
final class AppModule
{
}
PHP,
        'app/Who.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Provider;
use Stride\Http\Request;
use Stride\Http\RequestLifecycle;

#[Provider(scope: 'request')]
final class Who implements RequestLifecycle
{
    public static int $builds = 0;

    public readonly int $serial;

    public int $id = 0;

    public function __construct()
    {
        $this->serial = ++self::$builds;
    }

    public function onRequest(Request $request): void
    {
        $this->id = (int) ($request->header('x-user-id') ?? 0);
    }
}
PHP,
        'app/WhoMiddleware.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Closure;
use Stride\Http\MiddlewareInterface;
use Stride\Http\Request;
use Stride\Http\Response;

final class WhoMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly Who $who) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request)->withHeader('x-who-serial', (string) $this->who->serial);
    }
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Middleware;

#[Controller('')]
final class C
{
    #[Get('/who')]
    #[Middleware(WhoMiddleware::class)]
    public function who(Who $who): array
    {
        return ['id' => $who->id, 'serial' => $who->serial];
    }

    #[Get('/plain')]
    public function plain(Who $who): array
    {
        return ['id' => $who->id, 'serial' => $who->serial];
    }
}
PHP,
    ]);

    $client = new TestClient(Application::create($result->graph->appModule, root: $root));

    $first = $client->get('/who', ['x-user-id' => '7']);
    assertSame(['id' => 7, 'serial' => 1], json_decode($first->body, true), 'the lifecycle hook must run before the handler');
    assertSame('1', $first->headers['x-who-serial'], 'middleware and handler must share one scoped instance');

    $second = $client->get('/who', ['x-user-id' => '9']);
    assertSame(['id' => 9, 'serial' => 2], json_decode($second->body, true), 'each request gets a fresh scoped instance');
    assertSame('2', $second->headers['x-who-serial']);

    $plain = $client->get('/plain');
    assertSame(['id' => 0, 'serial' => 3], json_decode($plain->body, true), 'no state may leak into the next request');
});
