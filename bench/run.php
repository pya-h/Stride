<?php

declare(strict_types=1);

require dirname(__DIR__) . '/src/autoload.php';

use Stride\Application;
use Stride\Compiler\CompilationResult;
use Stride\Compiler\Compiler;
use Stride\Http\Request;
use Stride\Http\Response;

const SAMPLES = 3;
const WARMUP = 50;

/** @var list<string> $temporaryDirectories */
$temporaryDirectories = [];
register_shutdown_function(static function () use (&$temporaryDirectories): void {
    foreach ($temporaryDirectories as $directory) {
        removeTree($directory);
    }
});

/** @return array{ns: float, samples: list<float>} */
function measure(string $label, int $iterations, callable $operation): array
{
    for ($index = 0; $index < min(WARMUP, $iterations); $index++) {
        $operation();
    }

    $samples = [];
    for ($sample = 0; $sample < SAMPLES; $sample++) {
        $started = hrtime(true);
        for ($index = 0; $index < $iterations; $index++) {
            $operation();
        }
        $samples[] = (hrtime(true) - $started) / $iterations;
    }
    sort($samples);
    $median = $samples[intdiv(count($samples), 2)];

    return ['ns' => $median, 'samples' => $samples];
}

function formatTime(float $nanoseconds): string
{
    if ($nanoseconds >= 1_000_000) {
        return number_format($nanoseconds / 1_000_000, 3) . ' ms';
    }
    if ($nanoseconds >= 1_000) {
        return number_format($nanoseconds / 1_000, 3) . ' µs';
    }

    return number_format($nanoseconds, 1) . ' ns';
}

/** @param array<string, mixed> $row */
function tableRow(array $row): string
{
    return '| ' . implode(' | ', array_map(static fn (mixed $value): string => (string) $value, $row)) . ' |';
}

function temporaryDirectory(string $name): string
{
    $directory = sys_get_temp_dir() . '/stride-bench-' . getmypid() . '-' . bin2hex(random_bytes(4)) . '-' . $name;
    if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
        throw new RuntimeException('cannot create ' . $directory);
    }
    global $temporaryDirectories;
    $temporaryDirectories[] = $directory;

    return $directory;
}

function removeTree(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($directory);
}

function copyTree(string $source, string $destination): void
{
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST,
    );
    foreach ($iterator as $item) {
        $relative = substr($item->getPathname(), strlen($source) + 1);
        if ($relative === 'var' || str_starts_with($relative, 'var/')) {
            continue;
        }
        $target = $destination . '/' . $relative;
        if ($item->isDir()) {
            if (!is_dir($target)) {
                mkdir($target, 0777, true);
            }
            continue;
        }
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0777, true);
        }
        copy($item->getPathname(), $target);
    }
}

/** @param array<string, string> $files */
function writeFiles(string $root, array $files): void
{
    foreach ($files as $path => $contents) {
        $target = $root . '/' . ltrim($path, '/');
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0777, true);
        }
        file_put_contents($target, $contents);
    }
}

/** @param array<string, mixed> $config */
function storeArtifact(string $root, CompilationResult $result): void
{
    writeFiles($root, [
        'var/cache/stride/app.php' => $result->appFile,
        'var/cache/stride/routes.json' => $result->routesJson,
        'var/cache/stride/manifest.php' => $result->manifestFile,
        'var/cache/stride/preload.php' => $result->preloadFile,
    ]);
}

/** @return array{0: string, 1: CompilationResult, 2: object} */
function buildSkeleton(): array
{
    $root = temporaryDirectory('skeleton');
    copyTree(dirname(__DIR__) . '/skeleton', $root);
    $config = require $root . '/config/app.php';
    $result = (new Compiler($root, $config))->compile();
    if (!$result->ok()) {
        throw new RuntimeException('skeleton failed to compile');
    }
    storeArtifact($root, $result);
    require_once $root . '/var/cache/stride/app.php';
    $app = $result->appClass::create($config);

    return [$root, $result, $app];
}

/** @return array{0: string, 1: CompilationResult, 2: object, 3: float} */
function buildRouteFixture(int $routes): array
{
    $routes = max(2, $routes);
    $methods = intdiv($routes, 2);
    $namespace = 'Bench\\Fx' . $routes;
    $source = "<?php\n\ndeclare(strict_types=1);\n\nnamespace " . $namespace . ";\n\nuse Stride\\Attributes\\Controller;\nuse Stride\\Attributes\\Get;\n\n#[Controller('')]\nfinal class C\n{\n";
    for ($index = 1; $index <= $methods; $index++) {
        $source .= "    #[Get('/r" . $index . "')]\n    public function r" . $index . "(): array\n    {\n        return ['i' => " . $index . "];\n    }\n\n";
        $source .= "    #[Get('/p" . $index . "/{id:int}')]\n    public function p" . $index . "(int \$id): array\n    {\n        return ['i' => " . $index . ", 'id' => \$id];\n    }\n\n";
    }
    $source .= "}\n";

    $root = temporaryDirectory('routes-' . $routes);
    writeFiles($root, [
        'composer.json' => json_encode([
            'name' => 'stride/bench-fixture',
            'autoload' => ['psr-4' => [$namespace . '\\' => 'app/']],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        'config/app.php' => "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export([
            'app_module' => $namespace . '\\AppModule',
            'namespace' => $namespace . '\\',
            'paths' => ['app'],
            'debug' => false,
        ], true) . ";\n",
        'app/AppModule.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace " . $namespace . ";\n\nuse Stride\\Attributes\\Module;\n\n#[Module(controllers: [C::class])]\nfinal class AppModule\n{\n}\n",
        'app/C.php' => $source,
    ]);

    $config = require $root . '/config/app.php';
    $started = hrtime(true);
    $result = (new Compiler($root, $config))->compile();
    $compileMs = (hrtime(true) - $started) / 1e6;
    if (!$result->ok()) {
        throw new RuntimeException('route fixture with ' . $routes . ' routes failed to compile');
    }
    storeArtifact($root, $result);
    require_once $root . '/var/cache/stride/app.php';
    $app = $result->appClass::create($config);

    return [$root, $result, $app, $compileMs];
}

function commitHash(): string
{
    $command = 'git -C ' . escapeshellarg(dirname(__DIR__)) . ' rev-parse --short HEAD 2>/dev/null';
    $hash = trim((string) shell_exec($command));
    $status = trim((string) shell_exec('git -C ' . escapeshellarg(dirname(__DIR__)) . ' status --porcelain 2>/dev/null'));

    return ($hash === '' ? 'unknown' : $hash) . ($status === '' ? '' : '+dirty');
}

function cpuModel(): string
{
    $info = @file_get_contents('/proc/cpuinfo');
    if (is_string($info) && preg_match('/^model name\s*:\s*(.+)$/m', $info, $match) === 1) {
        return trim($match[1]);
    }

    return php_uname('m');
}

$startedAt = date('c');
[$skeletonRoot, $skeletonResult, $skeletonApp] = buildSkeleton();
$application = Application::create($skeletonResult->graph->appModule, root: $skeletonRoot);

$health = new Request('GET', '/health');
$list = new Request('GET', '/users', ['q' => 'ada', 'page' => '2']);
$me = new Request('GET', '/users/me', [], ['x-api-key' => 'dev-key', 'x-user-id' => '7']);
$create = new Request(
    'POST',
    '/users',
    [],
    ['content-type' => 'application/json'],
    '{"name":"Ada","email":"ada@example.com","age":30}',
);
$missing = new Request('GET', '/missing');
$options = new Request('OPTIONS', '/users');

$boot = measure('boot', 300, static fn (): Application => Application::create($skeletonResult->graph->appModule, root: $skeletonRoot));
$hello = measure('GET /health', 20_000, static fn (): Response => $application->handle($health));
$listBench = measure('GET /users', 10_000, static fn (): Response => $application->handle($list));
$meBench = measure('GET /users/me', 10_000, static fn (): Response => $application->handle($me));
$createBench = measure('POST /users', 10_000, static fn (): Response => $application->handle($create));
$missingBench = measure('GET /missing', 20_000, static fn (): Response => $application->handle($missing));
$optionsBench = measure('OPTIONS /users', 20_000, static fn (): Response => $application->handle($options));
$baseline = measure('bare Response::json', 50_000, static fn (): Response => Response::json(['status' => 'ok']));

$routing = [];
foreach ([20, 100, 1_000, 5_000] as $routeCount) {
    [$root, $result, $fixtureApp, $compileMs] = buildRouteFixture($routeCount);
    $router = $fixtureApp->router();
    $methods = intdiv($routeCount, 2);
    $staticPath = '/r' . $methods;
    $dynamicPath = '/p' . $methods . '/' . $methods;
    $iterations = $routeCount >= 1_000 ? 10_000 : 50_000;

    $staticMatch = measure('static match', $iterations, static fn (): array => $router->match('GET', $staticPath));
    $dynamicMatch = measure('dynamic match', $iterations, static fn (): array => $router->match('GET', $dynamicPath));
    $missMatch = measure('404 match', $iterations, static function () use ($router): void {
        try {
            $router->match('GET', '/definitely-missing');
        } catch (\Stride\Http\HttpException) {
        }
    });
    $routing[$routeCount] = [
        'compile_ms' => $compileMs,
        'artifact_bytes' => strlen($result->appFile),
        'static' => $staticMatch['ns'],
        'dynamic' => $dynamicMatch['ns'],
        'miss' => $missMatch['ns'],
    ];
    unset($router, $fixtureApp, $result);
}

$results = [
    'date' => $startedAt,
    'commit' => commitHash(),
    'php' => PHP_VERSION . ' (' . PHP_SAPI . ')',
    'opcache' => extension_loaded('Zend OPcache') ? 'loaded, enable=' . (ini_get('opcache.enable') ?: '0') . ', cli=' . (ini_get('opcache.enable_cli') ?: '0') : 'missing',
    'os' => php_uname('s') . ' ' . php_uname('r'),
    'cpu' => cpuModel(),
    'samples' => SAMPLES,
    'kernel' => [
        'boot' => $boot,
        'hello' => $hello,
        'list' => $listBench,
        'me' => $meBench,
        'create' => $createBench,
        'missing' => $missingBench,
        'options' => $optionsBench,
        'baseline' => $baseline,
    ],
    'routing' => $routing,
];

$directory = dirname(__DIR__) . '/bench/results';
if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
    throw new RuntimeException('cannot create benchmark result directory');
}
$date = date('Y-m-d');
file_put_contents($directory . '/kernel-' . $date . '.json', json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

$lines = [];
$lines[] = '# Stride PHP engine benchmark — ' . $date;
$lines[] = '';
$lines[] = '**Measured**, not modeled. In-process kernel only: no HTTP server, no network, no TLS.';
$lines[] = '';
$lines[] = '| Field | Value |';
$lines[] = '|---|---|';
$lines[] = tableRow(['Commit', $results['commit']]);
$lines[] = tableRow(['PHP', $results['php']]);
$lines[] = tableRow(['OS', $results['os']]);
$lines[] = tableRow(['CPU', $results['cpu']]);
$lines[] = tableRow(['Opcache', $results['opcache']]);
$lines[] = tableRow(['Samples', SAMPLES . ' runs, median reported']);
$lines[] = '';
$lines[] = '## Kernel scenarios';
$lines[] = '';
$lines[] = '| Scenario | Median | Throughput (1 process) |';
$lines[] = '|---|---:|---:|';
foreach (['hello' => 'GET /health', 'list' => 'GET /users?q=ada&page=2', 'me' => 'GET /users/me (middleware + request scope)', 'create' => 'POST /users (JSON + validation)', 'missing' => 'GET /missing (404)', 'options' => 'OPTIONS /users (405 table + 204)', 'baseline' => 'bare Response::json', 'boot' => 'Application::create (warm classes)'] as $key => $label) {
    $nanoseconds = $results['kernel'][$key]['ns'];
    $throughput = $nanoseconds > 0 ? number_format(1_000_000_000 / $nanoseconds) . ' req/s' : 'n/a';
    $lines[] = tableRow([$label, formatTime($nanoseconds), $throughput]);
}
$lines[] = '';
$lines[] = '`bare Response::json` is the smallest comparable baseline: encode one small array and';
$lines[] = 'construct a response, with no routing, middleware, binding or error handling.';
$lines[] = '';
$lines[] = '## Routing scale';
$lines[] = '';
$lines[] = 'The dynamic case matches the last declared dynamic route; the static case uses the static hash map. A miss scans the full table only for the linear-router comparison.';
$lines[] = '';
$lines[] = '| Routes | Compile | Artifact | Static match | Dynamic match | 404 |';
$lines[] = '|---:|---:|---:|---:|---:|---:|';
foreach ($routing as $count => $row) {
    $lines[] = tableRow([
        number_format($count),
        number_format($row['compile_ms'], 1) . ' ms',
        number_format($row['artifact_bytes'] / 1024, 1) . ' kB',
        formatTime($row['static']),
        formatTime($row['dynamic']),
        formatTime($row['miss']),
    ]);
}
$lines[] = '';
$lines[] = 'The 5,000-route row is the regression test for the design decision to avoid one combined';
$lines[] = 'PCRE pattern: matching stays flat instead of failing at the ~1,600-route pattern limit.';
$lines[] = '';

file_put_contents($directory . '/kernel-' . $date . '.md', implode("\n", $lines) . "\n");

echo implode("\n", $lines);
