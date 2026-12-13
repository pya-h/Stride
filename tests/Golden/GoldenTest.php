<?php

declare(strict_types=1);

namespace Stride\Tests\Golden;

use function Stride\Tests\assertContains;
use function Stride\Tests\assertNotContains;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertTrue;
use function Stride\Tests\buildSkeleton;
use function Stride\Tests\compileProject;
use function Stride\Tests\lintFile;
use function Stride\Tests\project;
use function Stride\Tests\reflectionWords;
use function Stride\Tests\repositoryRoot;
use function Stride\Tests\test;
use function Stride\Tests\writeFiles;

/** @return array<string, string> */
function goldenFiles(): array
{
    return [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(providers: [Service::class], controllers: [C::class])]
final class AppModule
{
}
PHP,
        'app/Service.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

final class Service
{
    public function value(): int
    {
        return 42;
    }
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Body;
use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Attributes\Name;
use Stride\Attributes\Post;
use Stride\Attributes\Response;

#[Controller('/things')]
final class C
{
    public function __construct(private readonly Service $service) {}

    #[Get('/{id:int}')]
    #[Name('things.show')]
    #[Response(200, ThingDto::class)]
    public function show(int $id): array
    {
        return ['id' => $this->service->value()];
    }

    #[Post('')]
    #[Name('things.create')]
    #[Response(201, ThingDto::class)]
    public function create(#[Body] ThingDto $dto): array
    {
        return ['id' => $dto->id];
    }
}
PHP,
        'app/ThingDto.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Validation\Attributes\Min;

final readonly class ThingDto
{
    public function __construct(#[Min(1)] public int $id) {}
}
PHP,
    ];
}

test('building the same project twice is byte-identical', function (): void {
    $root = project('golden-deterministic', goldenFiles());

    $first = compileProject($root);
    $second = compileProject($root);

    assertSame($first->appFile, $second->appFile);
    assertSame($first->routesJson, $second->routesJson);
    assertSame($first->manifestFile, $second->manifestFile);
    assertSame($first->preloadFile, $second->preloadFile);
    assertSame($first->appClass, $second->appClass);
});

test('generated app and validators lint cleanly', function (): void {
    $root = project('golden-lint', goldenFiles());
    $result = compileProject($root);
    writeFiles($root, ['var/cache/stride/app.php' => $result->appFile]);

    assertContains('No syntax errors', lintFile($root . '/var/cache/stride/app.php'));
});

test('the manifest records versions, source hash and boot plan', function (): void {
    $root = project('golden-manifest', goldenFiles());
    $result = compileProject($root);
    writeFiles($root, ['var/cache/stride/manifest.php' => $result->manifestFile]);
    $manifest = require $root . '/var/cache/stride/manifest.php';

    assertSame($result->graph->appModule, $manifest['app_module']);
    assertSame($result->appClass, $manifest['app_class']);
    assertSame('app.php', $manifest['app_file']);
    assertSame('auto', $manifest['engine']);
    assertTrue(strlen($manifest['source_hash']) === 40);
    assertTrue(count($manifest['boot']) >= 2);
});

test('routes.json has stable ids and sorted routes', function (): void {
    $root = project('golden-routes', goldenFiles());
    $result = compileProject($root);
    $routes = json_decode($result->routesJson, true);

    assertSame(2, $routes['schema']);
    assertSame(2, count($routes['routes']));
    assertSame('GET', $routes['routes'][0]['method']);
    assertSame('/things/{id:int}', $routes['routes'][0]['path']);
    assertSame('things.show', $routes['routes'][0]['name']);
    assertSame('POST', $routes['routes'][1]['method']);
    assertSame(1, $routes['routes'][0]['id']);
    assertSame(2, $routes['routes'][1]['id']);
});

test('the preload script boots the autoloader before the app', function (): void {
    $root = project('golden-preload', goldenFiles());
    $result = compileProject($root);
    writeFiles($root, ['var/cache/stride/preload.php' => $result->preloadFile]);

    assertContains('$root = dirname(__DIR__, 3);', $result->preloadFile);
    assertContains('vendor/autoload.php', $result->preloadFile);
    assertContains("require_once __DIR__ . '/app.php';", $result->preloadFile);
    assertContains('No syntax errors', lintFile($root . '/var/cache/stride/preload.php'));
});

test('the runtime has no reflection', function (): void {
    $root = repositoryRoot();
    $files = [];
    foreach (['src/Kernel', 'src/Http', 'src/Config', 'src/Validation', 'src/Testing'] as $directory) {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
    }
    $files[] = $root . '/src/Application.php';
    $files[] = buildSkeleton() . '/var/cache/stride/app.php';

    foreach ($files as $file) {
        assertSame([], reflectionWords($file), $file);
    }
});

test('a generated artifact has no reflection either', function (): void {
    $root = project('golden-no-reflection', goldenFiles());
    $result = compileProject($root);
    writeFiles($root, ['var/cache/stride/manifest.php' => $result->manifestFile]);

    assertSame([], reflectionWords($root . '/var/cache/stride/manifest.php'));
    assertNotContains('ReflectionClass', $result->appFile);
    assertNotContains('getAttributes', $result->appFile);
    assertNotContains('call_user_func', $result->appFile);
});
