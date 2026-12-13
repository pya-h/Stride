<?php

declare(strict_types=1);

// Router-only comparison of the PHP engine and the native extension.
// Usage: php -d extension=ext/target/release/libstride_ext.so bench/native.php

require dirname(__DIR__) . '/src/autoload.php';

use Stride\Compiler\Compiler;
use Stride\Http\HttpException;

const ITERATIONS = 50_000;
const SAMPLES = 5;
const WARMUP = 2_000;

if (!extension_loaded('stride')) {
    fwrite(STDERR, "error: the stride extension is not loaded; build it with `cd ext && cargo build --release -p stride-ext`\n");
    fwrite(STDERR, "       then run: php -d extension=ext/target/release/libstride_ext.so bench/native.php\n");
    exit(1);
}

/** @var list<string> $temporaryDirectories */
$temporaryDirectories = [];
register_shutdown_function(static function () use (&$temporaryDirectories): void {
    foreach ($temporaryDirectories as $directory) {
        removeTree($directory);
    }
});

function temporaryDirectory(string $name): string
{
    $directory = sys_get_temp_dir() . '/stride-native-bench-' . getmypid() . '/' . $name;
    if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
        fwrite(STDERR, "error: cannot create $directory\n");
        exit(1);
    }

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

/** @param array<string, string> $files */
function writeFiles(string $root, array $files): void
{
    foreach ($files as $path => $contents) {
        $target = $root . '/' . $path;
        if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0777, true) && !is_dir(dirname($target))) {
            fwrite(STDERR, 'error: cannot create ' . dirname($target) . "\n");
            exit(1);
        }
        file_put_contents($target, $contents);
    }
}

function routeProject(string $label, string $namespace, string $engine, int $pairs): string
{
    $methods = '';
    for ($index = 1; $index <= $pairs; $index++) {
        $methods .= "    #[Get('/s{$index}')]\n    public function s{$index}(): array\n    {\n        return [];\n    }\n\n";
        $methods .= "    #[Get('/p{$index}/{id:int}')]\n    public function p{$index}(int \$id): array\n    {\n        return [];\n    }\n\n";
    }

    $root = temporaryDirectory($label);
    writeFiles($root, [
        'composer.json' => json_encode(['autoload' => ['psr-4' => [$namespace . '\\' => 'app/']]]),
        'config/app.php' => "<?php\n\nreturn ['app_module' => {$namespace}\\AppModule::class, 'namespace' => '{$namespace}\\\\', 'paths' => ['app'], 'engine' => '{$engine}'];\n",
        'app/AppModule.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\nuse Stride\\Attributes\\Module;\n\n#[Module(controllers: [C::class])]\nfinal class AppModule\n{\n}\n",
        'app/C.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$namespace};\n\nuse Stride\\Attributes\\Controller;\nuse Stride\\Attributes\\Get;\n\n#[Controller('')]\nfinal class C\n{\n{$methods}}\n",
    ]);

    return $root;
}

function compiledApp(string $root): object
{
    $config = require $root . '/config/app.php';
    $result = (new Compiler($root, $config))->compile();
    if (!$result->ok()) {
        foreach ($result->diagnostics->all() as $diagnostic) {
            fwrite(STDERR, $diagnostic->format() . "\n");
        }
        exit(1);
    }
    writeFiles($root . '/var/cache/stride', [
        'app.php' => $result->appFile,
        'routes.json' => $result->routesJson,
        'manifest.php' => $result->manifestFile,
        'preload.php' => $result->preloadFile,
    ]);
    require_once $root . '/var/cache/stride/app.php';
    $class = $result->appClass;

    return $class::create($config);
}

function measure(callable $operation): float
{
    for ($index = 0; $index < WARMUP; $index++) {
        $operation();
    }

    $samples = [];
    for ($sample = 0; $sample < SAMPLES; $sample++) {
        $started = hrtime(true);
        for ($index = 0; $index < ITERATIONS; $index++) {
            $operation();
        }
        $samples[] = (hrtime(true) - $started) / ITERATIONS;
    }
    sort($samples);

    return $samples[intdiv(count($samples), 2)];
}

$pairs = max(1, (int) ($argv[1] ?? 2_500));
$phpRouter = compiledApp(routeProject('php', 'BenchPhp', 'php', $pairs))->router();
$nativeRouter = compiledApp(routeProject('native', 'BenchNative', 'auto', $pairs))->router();
printf("engines: %s / %s, routes: %d\n\n", $phpRouter->engine(), $nativeRouter->engine(), 2 * $pairs);

$scenarios = [
    'static /s1' => static fn (object $router) => $router->match('GET', '/s1'),
    'dynamic /p2500/9' => static fn (object $router) => $router->match('GET', '/p2500/9'),
    '404 /missing' => static function (object $router): void {
        try {
            $router->match('GET', '/missing');
        } catch (HttpException) {
        }
    },
];

printf("| Scenario | PHP engine | Native engine |\n|---|---:|---:|\n");
foreach ($scenarios as $label => $scenario) {
    $php = measure(static fn () => $scenario($phpRouter));
    $native = measure(static fn () => $scenario($nativeRouter));
    printf("| %s | %.0f ns | %.0f ns |\n", $label, $php, $native);
}
