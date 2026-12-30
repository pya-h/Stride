<?php

declare(strict_types=1);

namespace Stride\Tests\Integration;

use Stride\Cli\Console;

use function Stride\Tests\assertContains;
use function Stride\Tests\assertFalse;
use function Stride\Tests\assertSame;
use function Stride\Tests\assertTrue;
use function Stride\Tests\lintFile;
use function Stride\Tests\project;
use function Stride\Tests\repositoryRoot;
use function Stride\Tests\runCommand;
use function Stride\Tests\tempDirectory;
use function Stride\Tests\test;
use function Stride\Tests\writeFiles;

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
    assertContains('pdo drivers:', $result['stdout']);
    assertContains('artifact: present', $result['stdout']);
    assertContains('cache dir: writable', $result['stdout']);
    assertContains('orm client: not configured', $result['stdout']);
});

test('stride doctor reports the generated orm client', function (): void {
    $root = project('cli-orm-doctor', [
        'app/User.php' => "<?php\n\ndeclare(strict_types=1);\n",
        'app/Orm/Client.php' => "<?php\n\ndeclare(strict_types=1);\n",
    ], ['orm' => []]);

    $result = stride(['doctor', '--root', $root]);
    assertSame(0, $result['code']);
    assertContains('orm client: present (app/Orm/Client.php)', $result['stdout']);

    // Sources newer than the client are reported as possibly stale.
    touch($root . '/app/Orm/Client.php', time() - 10);
    $stale = stride(['doctor', '--root', $root]);
    assertContains('may be stale', $stale['stdout']);

    unlink($root . '/app/Orm/Client.php');
    $missing = stride(['doctor', '--root', $root]);
    assertContains('orm client: missing (app/Orm/Client.php)', $missing['stdout']);
});

test('stride help works with a broken config', function (): void {
    $root = project('cli-help-broken', [], []);
    file_put_contents($root . '/config/app.php', "<?php return 'broken';");

    $result = stride(['help', '--root', $root]);
    assertSame(0, $result['code'], $result['stderr']);
    assertContains('stride ', $result['stdout']);
});

test('stride doctor recognizes the orm client when only the generator is configured', function (): void {
    $root = project('cli-orm-doctor-gen-only', [
        'app/User.php' => "<?php\n\ndeclare(strict_types=1);\n",
        'app/Orm/Client.php' => "<?php\n\ndeclare(strict_types=1);\n",
    ], ['generators' => ['Stride\\Orm\\Codegen\\ClientGenerator']]);

    $result = stride(['doctor', '--root', $root]);
    assertSame(0, $result['code'], $result['stderr']);
    assertContains('orm client: present (app/Orm/Client.php)', $result['stdout']);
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
        'app/C.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {{NS}};\n\nuse Stride\\Attributes\\Controller;\nuse Stride\\Attributes\\Get;\n\n#[Controller('/')]\nfinal class C\n{\n    #[Get]\n    public function index(): array\n    {\n        return [];\n    }\n}\n",
    ]);

    $result = stride(['build', '--root', $root]);
    assertSame(1, $result['code']);
    assertContains('controller is not registered', $result['stderr']);
    assertFalse(is_dir($root . '/var/cache/stride'));
});

test('stride why explains registration and injection sites', function (): void {
    $root = cliProject();

    $byShortName = stride(['why', 'Greeter', '--root', $root]);
    assertSame(0, $byShortName['code'], $byShortName['stderr']);
    assertContains('Greeter', $byShortName['stdout']);
    assertContains('injected by:', $byShortName['stdout']);
    assertContains('boot position:', $byShortName['stdout']);

    $missing = stride(['why', 'Greeter', '--root', $root]);
    assertSame(0, $missing['code']);

    $unknown = stride(['why', 'NoSuchClassXYZ', '--root', $root]);
    assertSame(1, $unknown['code']);
    assertContains('no class', $unknown['stderr']);

    $noArgument = stride(['why', '--root', $root]);
    assertSame(2, $noArgument['code']);
});

test('stride graph prints modules and provider edges', function (): void {
    $root = cliProject();
    $result = stride(['graph', '--root', $root]);

    assertSame(0, $result['code'], $result['stderr']);
    assertContains('modules:', $result['stdout']);
    assertContains('providers:', $result['stdout']);
    assertContains('Greeter', $result['stdout']);
    assertContains('controllers=[', $result['stdout']);
});

test('stride build --incremental skips unchanged sources by content hash', function (): void {
    $root = cliProject();

    $first = stride(['build', '--incremental', '--root', $root]);
    assertSame(0, $first['code'], $first['stderr']);
    assertTrue(is_file($root . '/var/cache/stride/build-fingerprint.json'));
    $artifact = $root . '/var/cache/stride/app.php';
    $mtime = filemtime($artifact);

    // touching without editing is not a change under a content hash
    usleep(50_000);
    touch($root . '/app/C.php');
    $second = stride(['build', '--incremental', '--root', $root]);
    assertSame(0, $second['code'], $second['stderr']);
    assertContains('sources unchanged', $second['stdout']);
    assertSame($mtime, filemtime($artifact), 'the artifact must not be rewritten');

    file_put_contents($root . '/app/C.php', (string) file_get_contents($root . '/app/C.php') . "\n// changed\n");
    $third = stride(['build', '--incremental', '--root', $root]);
    assertSame(0, $third['code'], $third['stderr']);
    assertContains('built in', $third['stdout']);
});

test('stride doctor audits config env keys that have no defaults', function (): void {
    $root = cliProject('cli-doctor-env');
    writeFiles($root, [
        '.env' => "DOCTOR_TEST_PRESENT=yes\n",
        'config/app.php' => <<<'PHP'
<?php

declare(strict_types=1);

use function Stride\env;

// env('DOCTOR_TEST_COMMENTED')
return [
    'missing' => env('DOCTOR_TEST_MISSING'),
    'present' => env('DOCTOR_TEST_PRESENT'),
    'defaulted' => env('DOCTOR_TEST_DEFAULTED', 'fallback'),
    'single' => env("DOCTOR_TEST_SINGLE"),
];
PHP,
    ]);

    $result = stride(['doctor', '--root', $root]);
    assertSame(0, $result['code'], $result['stderr']);
    assertContains('env: 2 referenced key(s) missing (DOCTOR_TEST_MISSING, DOCTOR_TEST_SINGLE)', $result['stdout']);
    assertFalse(str_contains($result['stdout'], 'DOCTOR_TEST_PRESENT'));
    assertFalse(str_contains($result['stdout'], 'DOCTOR_TEST_DEFAULTED'));
    assertFalse(str_contains($result['stdout'], 'DOCTOR_TEST_COMMENTED'));

    writeFiles($root, [
        'config/app.php' => <<<'PHP'
<?php

declare(strict_types=1);

use function Stride\env;

return [
    'present' => env('DOCTOR_TEST_PRESENT'),
    'defaulted' => env('DOCTOR_TEST_DEFAULTED', 'fallback'),
    'real' => env('DOCTOR_TEST_REAL_ENV'),
];
PHP,
    ]);
    $_ENV['DOCTOR_TEST_REAL_ENV'] = 'set';
    try {
        ob_start();
        $code = Console::main(['stride', 'doctor', '--root', $root]);
        $out = (string) ob_get_clean();
    } finally {
        unset($_ENV['DOCTOR_TEST_REAL_ENV']);
    }
    assertSame(0, $code, $out);
    assertContains('env: ok', $out);
    assertFalse(str_contains($out, 'DOCTOR_TEST_REAL_ENV'));
});

test('stride env:gen writes typed config/env.php and prints the classmap hint', function (): void {
    $root = cliProject('cli-env-gen');
    writeFiles($root, [
        '.env' => "APP_NAME=Demo\nINT_PORT=8080\nNESTED__FLAG=true\n",
    ]);

    $result = stride(['env:gen', '--root', $root]);
    assertSame(0, $result['code'], $result['stderr']);
    assertContains('wrote config/env.php (3 keys)', $result['stdout']);
    assertContains('classmap', $result['stdout']);
    assertContains('config/env.php', $result['stdout']);
    assertContains('composer dump-autoload', $result['stdout']);

    $file = $root . '/config/env.php';
    assertTrue(is_file($file));
    lintFile($file);
    $contents = (string) file_get_contents($file);
    assertContains('final class Env', $contents);
    assertContains('public static function appName(): string', $contents);
    assertContains('public static function port(): int', $contents);
    assertContains('final class EnvNested', $contents);

    $help = stride(['help', '--root', $root]);
    assertSame(0, $help['code']);
    assertContains('env:gen', $help['stdout']);
    assertContains('--path', $help['stdout']);
    assertContains('--out', $help['stdout']);
    assertContains('--array', $help['stdout']);
    assertContains('schedule:work', $help['stdout']);
});

test('stride env:gen --array honours --path and --out', function (): void {
    $root = cliProject('cli-env-array');
    writeFiles($root, [
        'custom.env' => "FIELD_ONE=hello\nCOUNT=2\nNESTED__DEEP=1.5\n",
    ]);

    $result = stride([
        'env:gen',
        '--root', $root,
        '--array',
        '--path', 'custom.env',
        '--out', 'config/generated/env-array.php',
    ]);
    assertSame(0, $result['code'], $result['stderr']);
    assertContains('wrote config/generated/env-array.php (3 keys)', $result['stdout']);
    assertFalse(str_contains($result['stdout'], 'classmap'));
    assertFalse(str_contains($result['stdout'], 'composer dump-autoload'));
    assertFalse(is_file($root . '/config/env.php'));

    $file = $root . '/config/generated/env-array.php';
    assertTrue(is_file($file));
    lintFile($file);
    assertSame([
        'count' => 2,
        'fieldOne' => 'hello',
        'nested' => ['deep' => 1.5],
    ], require $file);
});

test('stride env:gen rejects missing files and invalid env keys', function (): void {
    $root = cliProject('cli-env-errors');
    $missing = stride(['env:gen', '--root', $root]);
    assertSame(1, $missing['code']);
    assertContains('env file not found', $missing['stderr']);
    assertFalse(is_file($root . '/config/env.php'));

    writeFiles($root, ['.env' => "INT_BAD=abc\n"]);
    $mismatch = stride(['env:gen', '--root', $root]);
    assertSame(1, $mismatch['code']);
    assertContains('INT_BAD', $mismatch['stderr']);
    assertContains('forced to int', $mismatch['stderr']);
    assertFalse(is_file($root . '/config/env.php'));

    writeFiles($root, ['.env' => "INT_FOO=1\nFOO=2\n"]);
    $conflict = stride(['env:gen', '--root', $root]);
    assertSame(1, $conflict['code']);
    assertContains('INT_FOO', $conflict['stderr']);
    assertContains('FOO', $conflict['stderr']);
    assertFalse(is_file($root . '/config/env.php'));
});

test('stride env:gen --check detects stale and missing outputs', function (): void {
    $root = cliProject('cli-env-check');
    writeFiles($root, ['.env' => "APP_NAME=Demo\nINT_PORT=8080\n"]);

    $missing = stride(['env:gen', '--check', '--root', $root]);
    assertSame(1, $missing['code']);
    assertContains('artifact is stale: config/env.php', $missing['stderr']);
    assertFalse(is_file($root . '/config/env.php'));

    assertSame(0, stride(['env:gen', '--root', $root])['code']);
    $file = $root . '/config/env.php';
    $before = (string) file_get_contents($file);

    $fresh = stride(['env:gen', '--check', '--root', $root]);
    assertSame(0, $fresh['code'], $fresh['stderr']);
    assertContains('up to date', $fresh['stdout']);

    writeFiles($root, ['.env' => "APP_NAME=Demo\nINT_PORT=8080\nEXTRA_VALUE=new\n"]);
    $stale = stride(['env:gen', '--check', '--root', $root]);
    assertSame(1, $stale['code']);
    assertContains('artifact is stale: config/env.php', $stale['stderr']);
    assertSame($before, (string) file_get_contents($file), '--check must not rewrite the output');

    assertSame(0, stride(['env:gen', '--array', '--out', 'config/env-array.php', '--root', $root])['code']);
    $arrayFresh = stride(['env:gen', '--array', '--out', 'config/env-array.php', '--check', '--root', $root]);
    assertSame(0, $arrayFresh['code'], $arrayFresh['stderr']);
    assertContains('up to date', $arrayFresh['stdout']);
});

test('stride env:gen --out - prints generated source without writing', function (): void {
    $root = cliProject('cli-env-stdout');
    writeFiles($root, ['.env' => "FIELD_ONE=hello\nINT_COUNT=2\n"]);

    $class = stride(['env:gen', '--root', $root, '--out', '-']);
    assertSame(0, $class['code'], $class['stderr']);
    assertTrue(str_starts_with($class['stdout'], "<?php\n"));
    assertContains('final class Env', $class['stdout']);
    assertContains('public static function fieldOne(): string', $class['stdout']);
    assertFalse(str_contains($class['stdout'], 'wrote '));
    assertFalse(str_contains($class['stdout'], 'composer dump-autoload'));
    assertFalse(is_file($root . '/config/env.php'));

    $array = stride(['env:gen', '--root', $root, '--array', '--out', '-']);
    assertSame(0, $array['code'], $array['stderr']);
    assertTrue(str_starts_with($array['stdout'], "<?php\n"));
    assertContains("'fieldOne' => 'hello'", $array['stdout']);
    assertContains("'count' => 2", $array['stdout']);
    assertFalse(is_file($root . '/config/env.php'));

    $invalid = stride(['env:gen', '--root', $root, '--out', '-', '--check']);
    assertSame(2, $invalid['code']);
    assertContains('--check cannot be combined with --out -', $invalid['stderr']);
});

test('stride config:dump masks sensitive keys and supports --json', function (): void {
    $root = project('cli-config-dump', [], [
        'name' => 'Demo',
        'nested' => ['value' => 'visible'],
        'secret' => 'top-secret',
        'api_key' => 'abc123',
        'note' => 'token-in-value',
        'database' => [
            'dsn' => 'sqlite::memory:',
            'host' => 'localhost',
        ],
        'auth' => [
            'user' => 'admin',
            'password' => 'pw',
        ],
    ]);

    $text = stride(['config:dump', '--root', $root]);
    assertSame(0, $text['code'], $text['stderr']);
    assertContains('name = Demo', $text['stdout']);
    assertContains('nested = array(1)', $text['stdout']);
    assertContains('nested.value = visible', $text['stdout']);
    assertContains('secret = ***', $text['stdout']);
    assertContains('api_key = ***', $text['stdout']);
    assertContains('note = token-in-value', $text['stdout']);
    assertContains('database = array(2)', $text['stdout']);
    assertContains('database.dsn = ***', $text['stdout']);
    assertContains('database.host = localhost', $text['stdout']);
    assertContains('auth = ***', $text['stdout']);
    assertFalse(str_contains($text['stdout'], 'top-secret'));
    assertFalse(str_contains($text['stdout'], 'abc123'));
    assertFalse(str_contains($text['stdout'], 'sqlite::memory:'));
    assertFalse(str_contains($text['stdout'], 'admin'));
    assertFalse(str_contains($text['stdout'], 'pw'));

    $json = stride(['config:dump', '--json', '--root', $root]);
    assertSame(0, $json['code'], $json['stderr']);
    $decoded = json_decode($json['stdout'], true);
    assertTrue(is_array($decoded));
    assertSame('***', $decoded['secret']);
    assertSame('***', $decoded['api_key']);
    assertSame('token-in-value', $decoded['note']);
    assertSame('visible', $decoded['nested']['value']);
    assertSame('***', $decoded['database']['dsn']);
    assertSame('localhost', $decoded['database']['host']);
    assertSame('***', $decoded['auth']);
    assertTrue(!str_contains($json['stdout'], 'top-secret'));
});

test('stride new scaffolds a buildable project', function (): void {
    $parent = tempDirectory('scaffold');
    $target = $parent . '/myapp';

    $created = stride(['new', $target]);
    assertSame(0, $created['code'], $created['stderr']);
    assertTrue(is_file($target . '/public/index.php'));
    assertTrue(is_file($target . '/server.php'));
    assertTrue(is_file($target . '/config/app.php'));

    $composer = json_decode((string) file_get_contents($target . '/composer.json'), true);
    $repositoryUrl = $composer['repositories'][0]['url'];
    assertTrue(is_string($repositoryUrl));
    // Relative to the generated composer.json: portable across machines.
    assertTrue(!str_starts_with($repositoryUrl, '/'), 'path repository must be relative, got: ' . $repositoryUrl);
    assertSame(realpath(repositoryRoot()), realpath($target . '/' . $repositoryUrl));

    $again = stride(['new', $target]);
    assertSame(2, $again['code']);
    assertContains('not empty', $again['stderr']);

    $forced = stride(['new', '--force', $target]);
    assertSame(0, $forced['code'], $forced['stderr']);

    $build = stride(['build', '--root', $target]);
    assertSame(0, $build['code'], $build['stderr']);
    assertTrue(is_file($target . '/var/cache/stride/app.php'));
});

test('stride new resolves symlinked target directories', function (): void {
    // macOS temp dirs sit under /var, a symlink to /private/var: the link adds
    // path depth, so a lexical relative URL no longer resolves. Reproduce that
    // shape with a link whose target is deeper than the link itself.
    $parent = tempDirectory('scaffold-link');
    mkdir($parent . '/deep/nested', 0777, true);
    symlink($parent . '/deep/nested', $parent . '/link');
    $target = $parent . '/link/app';

    $created = stride(['new', $target]);
    assertSame(0, $created['code'], $created['stderr']);

    $composer = json_decode((string) file_get_contents($target . '/composer.json'), true);
    $repositoryUrl = $composer['repositories'][0]['url'];
    assertTrue(!str_starts_with($repositoryUrl, '/'), 'path repository must be relative, got: ' . $repositoryUrl);
    assertSame(realpath(repositoryRoot()), realpath($target . '/' . $repositoryUrl));
});

test('stride contract:generate reports generator validation errors cleanly', function (): void {
    $root = project('cli-contract-generate', [], [
        'cli' => ['providers' => [\Stride\ContractFirst\ContractFirstCommandProvider::class]],
    ]);
    writeFiles($root, [
        'contract.json' => '{"openapi":"3.1.0","paths":{},"components":{"schemas":{"Bad":{"oneOf":[{"type":"string"},{"type":"integer"}]}}}}',
    ]);

    $result = stride(['contract:generate', '--root', $root, '--openapi', 'contract.json', '--namespace', 'App\\Contract']);
    assertSame(1, $result['code']);
    assertContains("error: unsupported contract schema construct 'oneOf'", $result['stderr']);
    assertFalse(str_contains($result['stderr'], 'Stack trace'));
    assertFalse(is_dir($root . '/app/Contract'));
});
