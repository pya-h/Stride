<?php

declare(strict_types=1);

// Request-level comparison of the Stride PHP engine, the native extension and Slim 4.
//
//   php bench/engines.php                    # Stride only
//   php -d extension=ext/target/release/libstride_ext.so bench/engines.php
//   SLIM_AUTOLOAD=/tmp/slim-bench/vendor/autoload.php php bench/engines.php
//
// Slim is not a dependency of this repo; install it in a scratch project:
//   composer require slim/slim:^4 slim/psr7:^1

require dirname(__DIR__) . '/src/autoload.php';

use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Stride\Application;
use Stride\Compiler\Compiler;
use Stride\Http\Request;

const SAMPLES = 5;
const WARMUP = 500;

$sizes = array_slice($argv, 1) === []
    ? [10, 100, 1_000, 5_000]
    : array_map(intval(...), array_slice($argv, 1));

$slimAutoload = getenv('SLIM_AUTOLOAD');
$slim = is_string($slimAutoload) && is_file($slimAutoload);
if ($slim) {
    require $slimAutoload;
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
    $directory = sys_get_temp_dir() . '/stride-engine-bench-' . getmypid() . '/' . $name;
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

function compiledApp(string $root): Application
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
    return Application::create($config['app_module'], root: $root);
}

function slimApp(int $pairs): App
{
    $app = AppFactory::create();
    $app->addRoutingMiddleware();
    $app->addErrorMiddleware(false, false, false);
    $handler = static function ($request, $response) {
        $response->getBody()->write('[]');

        return $response->withHeader('content-type', 'application/json');
    };
    for ($index = 1; $index <= $pairs; $index++) {
        $app->get('/s' . $index, $handler);
        $app->get('/p' . $index . '/{id:[0-9]+}', $handler);
    }

    return $app;
}

function iterationsFor(int $routes): int
{
    return match (true) {
        $routes <= 100 => 20_000,
        $routes <= 1_000 => 10_000,
        default => 5_000,
    };
}

function measure(callable $operation, int $iterations): float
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

    return $samples[intdiv(count($samples), 2)];
}

$native = extension_loaded('stride');
$engines = $native ? ['php', 'native'] : ['php'];

echo 'engines: ' . implode(', ', $engines) . ($slim ? ', slim 4' : '') . "\n\n";
echo "| Routes | Framework | static /s1 | dynamic /pN/9 | 404 /missing |\n";
echo "|---:|---|---:|---:|---:|\n";

foreach ($sizes as $routes) {
    $pairs = max(1, intdiv($routes, 2));
    $iterations = iterationsFor($routes);

    foreach ($engines as $engine) {
        $namespace = 'Bench' . ucfirst($engine) . $routes;
        $app = compiledApp(routeProject($engine . '-' . $routes, $namespace, $engine, $pairs));
        $static = new Request('GET', '/s1');
        $dynamic = new Request('GET', '/p' . $pairs . '/9');
        $missing = new Request('GET', '/missing');
        printf(
            "| %s | Stride (%s) | %.0f ns | %.0f ns | %.0f ns |\n",
            number_format(2 * $pairs),
            $engine === 'native' ? 'native' : 'PHP',
            measure(static fn () => $app->handle($static), $iterations),
            measure(static fn () => $app->handle($dynamic), $iterations),
            measure(static fn () => $app->handle($missing), $iterations),
        );
    }

    if ($slim) {
        $app = slimApp($pairs);
        $requestFactory = new ServerRequestFactory();
        $static = $requestFactory->createServerRequest('GET', '/s1');
        $dynamic = $requestFactory->createServerRequest('GET', '/p' . $pairs . '/9');
        $missing = $requestFactory->createServerRequest('GET', '/missing');
        printf(
            "| %s | Slim 4 | %.0f ns | %.0f ns | %.0f ns |\n",
            number_format(2 * $pairs),
            measure(static fn () => $app->handle($static), $iterations),
            measure(static fn () => $app->handle($dynamic), $iterations),
            measure(static fn () => $app->handle($missing), $iterations),
        );
    }
}
