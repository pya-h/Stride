<?php

declare(strict_types=1);

namespace Stride\Tests\Integration;

use function Stride\Tests\assertContains;
use function Stride\Tests\assertFalse;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertTrue;
use function Stride\Tests\project;
use function Stride\Tests\repositoryRoot;
use function Stride\Tests\runCommand;
use function Stride\Tests\test;

function cliProject(string $name = 'cli-app'): string
{
    return project($name, [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(providers: [Greeter::class], controllers: [C::class])]
final class AppModule
{
}
PHP,
        'app/Greeter.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

final class Greeter
{
    public function greet(): string
    {
        return 'hello';
    }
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
    public function __construct(private readonly Greeter $greeter) {}

    #[Get('/hello')]
    #[Name('hello')]
    public function hello(): array
    {
        return ['message' => $this->greeter->greet()];
    }
}
PHP,
        'public/index.php' => "<?php\n\nrequire getenv('STRIDE_AUTOLOAD');\n",
    ]);
}

/**
 * @param list<string> $arguments
 * @return array{code: int, stdout: string, stderr: string}
 */
function stride(array $arguments): array
{
    return runCommand([PHP_BINARY, repositoryRoot() . '/bin/stride', ...$arguments]);
}

test('stride build writes all four artifacts and --check agrees', function (): void {
    $root = cliProject();
    $build = stride(['build', '--root', $root]);

    assertSame(0, $build['code'], $build['stderr'] . $build['stdout']);
    foreach (['app.php', 'routes.json', 'manifest.php', 'preload.php'] as $file) {
        assertTrue(is_file($root . '/var/cache/stride/' . $file), $file);
    }

    $check = stride(['build', '--check', '--root', $root]);
    assertSame(0, $check['code']);
    assertContains('up to date', $check['stdout']);
});

test('stride build --check fails after a source edit', function (): void {
    $root = cliProject();
    assertSame(0, stride(['build', '--root', $root])['code']);

    $file = $root . '/app/C.php';
    file_put_contents($file, (string) file_get_contents($file) . "\n// changed\n");

    $check = stride(['build', '--check', '--root', $root]);
    assertSame(1, $check['code']);
    assertContains('var/cache/stride/manifest.php', $check['stderr']);
});

test('stride check prints a summary and route count', function (): void {
    $root = cliProject();
    $result = stride(['check', '--root', $root]);

    assertSame(0, $result['code']);
    assertContains('ok:', $result['stdout']);
    assertContains('1 routes', $result['stdout']);
});

test('stride routes and routes --json expose the compiled table', function (): void {
    $root = cliProject();
    $text = stride(['routes', '--root', $root]);
    assertSame(0, $text['code']);
    assertContains('GET     /api/hello', $text['stdout']);
    assertContains('name=hello', $text['stdout']);
    assertContains('source: app/C.php', $text['stdout']);

    $json = stride(['routes', '--json', '--root', $root]);
    assertSame(0, $json['code']);
    $decoded = json_decode($json['stdout'], true);
    assertSame(2, $decoded['schema']);
    assertSame('/api/hello', $decoded['routes'][0]['path']);
    assertSame('hello', $decoded['routes'][0]['name']);
});

test('stride graph --boot prints construction order', function (): void {
    $root = cliProject();
    $result = stride(['graph', '--boot', '--root', $root]);

    assertSame(0, $result['code']);
    assertContains('eager', $result['stdout']);
    assertContains('App\\Fx', $result['stdout']);
    assertContains('eager', $result['stdout']);
});

test('stride doctor reports the environment and artifact', function (): void {
    $root = cliProject();
    assertSame(0, stride(['build', '--root', $root])['code']);
    $result = stride(['doctor', '--root', $root]);

    assertSame(0, $result['code']);
    assertContains('php:', $result['stdout']);
    assertContains('opcache:', $result['stdout']);
    assertContains('artifact: present', $result['stdout']);
    assertContains('cache dir: writable', $result['stdout']);
});

test('the engine flag is stored in the manifest', function (): void {
    $root = cliProject();
    assertSame(0, stride(['build', '--engine=php', '--root', $root])['code']);
    $manifest = require $root . '/var/cache/stride/manifest.php';
    assertSame('php', $manifest['engine']);

    assertSame(0, stride(['build', '--engine=native', '--root', $root])['code']);
    $manifest = require $root . '/var/cache/stride/manifest.php';
    assertSame('native', $manifest['engine']);
});

test('bad cli options fail with exit code 2', function (): void {
    $root = cliProject();

    $engine = stride(['build', '--engine=bogus', '--root', $root]);
    assertSame(2, $engine['code']);
    assertContains('--engine must be', $engine['stderr']);

    $command = stride(['nope', '--root', $root]);
    assertSame(2, $command['code']);
});

test('a failed build writes no artifact and exits 1', function (): void {
    $root = project('cli-bad', [
        'app/AppModule.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Module;\n\n#[Module]\nfinal class AppModule\n{\n}\n",
        'app/C.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Controller;\nuse Stride\\Attributes\\Get;\n\n#[Controller('/')]\nfinal class C\n{\n    #[Get('')]\n    public function index(): array\n    {\n        return [];\n    }\n}\n",
    ]);

    $result = stride(['build', '--root', $root]);
    assertSame(1, $result['code']);
    assertContains('controller is not registered', $result['stderr']);
    assertFalse(is_dir($root . '/var/cache/stride'));
});
