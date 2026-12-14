<?php

declare(strict_types=1);

namespace Stride\Cli;

use Stride\Application;
use Stride\Compiler\CompilationResult;
use Stride\Compiler\Compiler;
use Stride\Compiler\Graph;
use Stride\Compiler\OpenApiEmitter;
use Stride\Compiler\ServiceDefinition;
use Stride\Config\Env;
use Stride\Engine\Engines;
use Stride\Engine\NativeEngine;
use Stride\Version\Version;
use Throwable;

/**
 * @phpstan-type CliOptions array{command: ?string, root: ?string, check: bool, json: bool, boot: bool, engine: ?string, host: string, port: int, workers: int, output: ?string, error: ?string}
 */
final class Console
{
    /** @param list<string> $argv */
    public static function main(array $argv): int
    {
        $parsed = self::parse(array_slice($argv, 1));
        if ($parsed['error'] !== null) {
            fwrite(STDERR, 'error: ' . $parsed['error'] . "\n");

            return 2;
        }

        $command = $parsed['command'] ?? 'help';
        if ($command === 'help' || $command === '-h' || $command === '--help') {
            self::help();

            return 0;
        }

        $root = $parsed['root'] ?? (getcwd() ?: '.');
        $root = realpath($root) ?: $root;
        $root = rtrim($root, '/');

        Env::load($root);

        $configFile = $root . '/config/app.php';
        $config = is_file($configFile) ? require $configFile : [];
        if (!is_array($config)) {
            fwrite(STDERR, "error: config/app.php must return an array\n");

            return 2;
        }
        if ($parsed['engine'] !== null) {
            if (!in_array($parsed['engine'], ['php', 'auto', 'native'], true)) {
                fwrite(STDERR, "error: --engine must be php, auto or native\n");

                return 2;
            }
            $config['engine'] = $parsed['engine'];
        }

        return match ($command) {
            'build' => self::build($root, $config, $parsed),
            'check' => self::check($root, $config),
            'routes' => self::routes($root, $config, $parsed),
            'graph' => self::graph($root, $config, $parsed),
            'doctor' => self::doctor($root, $config),
            'dev' => self::dev($root, $config, $parsed),
            'serve' => self::serve($root, $config, $parsed),
            'openapi' => self::openapi($root, $config, $parsed),
            default => self::unknown($command),
        };
    }

    /**
     * @param list<string> $args
     * @return CliOptions
     */
    private static function parse(array $args): array
    {
        $result = [
            'command' => null,
            'root' => null,
            'check' => false,
            'json' => false,
            'boot' => false,
            'engine' => null,
            'host' => '127.0.0.1',
            'port' => 8080,
            'workers' => 1,
            'output' => null,
            'error' => null,
        ];

        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $arg = $args[$i];
            if ($arg === '--check') {
                $result['check'] = true;
                continue;
            }
            if ($arg === '--json') {
                $result['json'] = true;
                continue;
            }
            if ($arg === '--boot') {
                $result['boot'] = true;
                continue;
            }
            if (in_array($arg, ['-h', '--help'], true)) {
                $result['command'] = 'help';
                continue;
            }
            if ($arg === '--root' || $arg === '--engine' || $arg === '--host' || $arg === '--port' || $arg === '--workers' || $arg === '--output') {
                if (!isset($args[$i + 1])) {
                    $result['error'] = $arg . ' needs a value';

                    return $result;
                }
                $value = $args[++$i];
                self::setOption($result, substr($arg, 2), $value);
                continue;
            }
            if (str_starts_with($arg, '--') && str_contains($arg, '=')) {
                [$name, $value] = explode('=', $arg, 2);
                self::setOption($result, substr($name, 2), $value);
                continue;
            }
            if (str_starts_with($arg, '-')) {
                $result['error'] = 'unknown option ' . $arg;

                return $result;
            }
            if ($result['command'] !== null) {
                $result['error'] = 'unexpected argument ' . $arg;

                return $result;
            }
            $result['command'] = $arg;
        }

        if ($result['port'] < 1 || $result['port'] > 65535) {
            $result['error'] = 'port must be between 1 and 65535';
        }
        if ($result['workers'] < 1) {
            $result['error'] = 'workers must be at least 1';
        }

        return $result;
    }

    /** @param CliOptions $result */
    private static function setOption(array &$result, string $name, string $value): void
    {
        switch ($name) {
            case 'root':
                $result['root'] = $value;
                break;
            case 'engine':
                $result['engine'] = $value;
                break;
            case 'host':
                $result['host'] = $value;
                break;
            case 'port':
                $result['port'] = (int) $value;
                break;
            case 'workers':
                $result['workers'] = (int) $value;
                break;
            case 'output':
                $result['output'] = $value;
                break;
            default:
                $result['error'] = 'unknown option --' . $name;
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $options
     */
    private static function build(string $root, array $config, array $options): int
    {
        $started = hrtime(true);
        $result = (new Compiler($root, $config))->compile();
        if (!self::printDiagnostics($result)) {
            return 1;
        }

        $files = self::artifacts($result);

        if ($options['check']) {
            $stale = [];
            foreach ($files as $name => $content) {
                $path = $root . '/var/cache/stride/' . $name;
                if (!is_file($path) || file_get_contents($path) !== $content) {
                    $stale[] = 'var/cache/stride/' . $name;
                }
            }
            if ($stale !== []) {
                fwrite(STDERR, "artifact is stale:\n");
                foreach ($stale as $file) {
                    fwrite(STDERR, '  ' . $file . "\n");
                }

                return 1;
            }
            echo "artifact is up to date\n";

            return 0;
        }

        $directory = $root . '/var/cache/stride';
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            fwrite(STDERR, 'error: cannot create ' . $directory . "\n");

            return 1;
        }

        foreach ($files as $name => $content) {
            $path = $directory . '/' . $name;
            $temporary = $path . '.tmp.' . getmypid();
            if (file_put_contents($temporary, $content) === false || !rename($temporary, $path)) {
                @unlink($temporary);
                fwrite(STDERR, 'error: cannot write ' . $path . "\n");

                return 1;
            }
            @chmod($path, 0644);
        }

        $graph = $result->graph;
        $bindings = count($graph->bindings);
        $parameters = 0;
        foreach ($graph->routes as $route) {
            $parameters += count($route->bindings);
        }

        $elapsed = (hrtime(true) - $started) / 1e6;
        echo 'stride ' . Version::VERSION . "\n";
        echo '  discovered ' . count($graph->discovered) . " classes\n";
        echo '  checked ' . count($graph->modules) . ' modules, ' . self::countKind($graph, 'controller') . ' controllers, '
            . count($graph->routes) . ' routes, ' . self::countKind($graph, 'provider') . " providers\n";
        echo '  inferred ' . $bindings . ' bindings, ' . $parameters . " parameter bindings\n";
        foreach ($files as $name => $content) {
            echo '  wrote var/cache/stride/' . str_pad($name, 14) . ' (' . self::size(strlen($content)) . ")\n";
        }
        $choice = Engines::select($graph->engine);
        echo '  engine: ' . $graph->engine
            . ($choice->engine->name() === $graph->engine ? '' : ' -> ' . $choice->engine->name())
            . ($choice->fallbackReason === null ? '' : ' (' . $choice->fallbackReason . ')') . "\n";
        echo '  built in ' . number_format($elapsed, 1) . " ms\n";

        return 0;
    }

    /** @param array<string, mixed> $config */
    private static function check(string $root, array $config): int
    {
        $result = (new Compiler($root, $config))->compile();
        if (!self::printDiagnostics($result)) {
            return 1;
        }

        $graph = $result->graph;
        echo 'ok: ' . count($graph->modules) . ' modules, ' . self::countKind($graph, 'controller') . ' controllers, '
            . count($graph->routes) . ' routes, ' . self::countKind($graph, 'provider') . " providers\n";

        return 0;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $options
     */
    private static function routes(string $root, array $config, array $options): int
    {
        $result = (new Compiler($root, $config))->compile();
        if (!self::printDiagnostics($result)) {
            return 1;
        }

        if ($options['json']) {
            echo $result->routesJson;

            return 0;
        }

        foreach ($result->graph->routes as $route) {
            $name = $route->name === null ? '' : '  name=' . $route->name;
            echo str_pad($route->method, 7) . ' ' . $route->path . $name . "\n";
            echo '  handler: ' . $route->controller . '::' . $route->handler . "\n";
            $params = [];
            foreach ($route->params as $param) {
                $params[] = $param->name . ':' . $param->type . ($param->optional ? '?' : '');
            }
            if ($params !== []) {
                echo '  params: ' . implode(', ', $params) . "\n";
            }
            $bindings = [];
            foreach ($route->bindings as $binding) {
                $bindings[] = $binding->parameter . '=' . $binding->kind
                    . ($binding->kind === 'provider' || $binding->kind === 'body' || $binding->kind === 'query_dto' ? ':' . $binding->type : '');
            }
            if ($bindings !== []) {
                echo '  bindings: ' . implode(', ', $bindings) . "\n";
            }
            if ($route->middleware !== []) {
                echo '  middleware: ' . implode(', ', $route->middleware) . "\n";
            }
            if ($route->throws !== []) {
                $throws = [];
                foreach ($route->throws as $mapping) {
                    $throws[] = $mapping->exception . '=>' . $mapping->status;
                }
                echo '  throws: ' . implode(', ', $throws) . "\n";
            }
            if ($route->file !== null) {
                echo '  source: ' . self::relative($root, $route->file) . ':' . $route->line . "\n";
            }
        }

        return 0;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $options
     */
    private static function graph(string $root, array $config, array $options): int
    {
        $result = (new Compiler($root, $config))->compile();
        if (!self::printDiagnostics($result)) {
            return 1;
        }

        $graph = $result->graph;
        if (!$options['boot']) {
            echo 'modules: ' . count($graph->modules) . ', providers: ' . self::countKind($graph, 'provider')
                . ', routes: ' . count($graph->routes) . "\n";
            echo "use --boot for construction order\n";

            return 0;
        }

        $order = self::constructionOrder($graph);
        foreach ($order as $service) {
            $dependencies = [];
            foreach ($service->dependencies as $dependency) {
                if ($dependency->kind === 'service') {
                    $dependencies[] = ($dependency->type === $dependency->target
                        ? $dependency->type
                        : $dependency->type . ' as ' . $dependency->target) . ($dependency->proxy ? ' (proxy)' : '');
                }
            }
            $lazyController = false;
            if ($service->kind === 'controller') {
                foreach ($service->dependencies as $dependency) {
                    $target = $graph->services[$dependency->target] ?? null;
                    if ($target !== null && $target->lazy) {
                        $lazyController = true;
                        break;
                    }
                }
            }
            $line = '  ' . str_pad($service->scope === 'request' ? 'request' : (($service->lazy || $lazyController) ? 'lazy' : 'eager'), 8)
                . $service->class;
            if ($dependencies !== []) {
                $line .= ' <- ' . implode(', ', $dependencies);
            }
            echo $line . "\n";
        }

        if ($graph->globalMiddleware !== []) {
            echo "\n  global middleware: " . implode(', ', $graph->globalMiddleware) . "\n";
        }
        if ($graph->exceptionHandler !== null) {
            echo '  exception handler: ' . $graph->exceptionHandler . "\n";
        }

        return 0;
    }

    /** @param array<string, mixed> $config */
    private static function doctor(string $root, array $config): int
    {
        $artifact = $root . '/var/cache/stride/manifest.php';
        $cache = $root . '/var/cache/stride';

        echo 'stride ' . Version::VERSION . "\n";
        echo '  php: ' . PHP_VERSION . ' (' . PHP_SAPI . ")\n";
        echo '  opcache: ' . (extension_loaded('Zend OPcache') ? 'loaded' : 'missing')
            . ', enable=' . (ini_get('opcache.enable') ?: '0')
            . ', cli=' . (ini_get('opcache.enable_cli') ?: '0') . "\n";
        echo '  preload: ' . ((string) ini_get('opcache.preload') !== '' ? (string) ini_get('opcache.preload') : 'none') . "\n";
        $native = new NativeEngine();
        echo '  native extension: ' . ($native->available() ? 'loaded (' . ($native->version() ?? 'unknown') . ')' : 'not loaded') . "\n";
        echo '  artifact: ' . (is_file($artifact) ? 'present' : 'missing') . "\n";
        if (is_file($artifact)) {
            /** @var array<string, mixed> $manifest */
            $manifest = require $artifact;
            $choice = Engines::select((string) ($manifest['engine'] ?? 'auto'));
            echo '    engine: ' . $choice->engine->name()
                . ($choice->fallbackReason === null ? '' : ' (requested ' . $choice->requested . ': ' . $choice->fallbackReason . ')')
                . ', app: ' . (string) ($manifest['app_class'] ?? 'unknown') . "\n";
        }
        echo '  cache dir: ' . (is_dir($cache) ? (is_writable($cache) ? 'writable' : 'not writable') : 'missing') . "\n";
        echo '  config: ' . (isset($config['app_module']) && is_string($config['app_module']) ? $config['app_module'] : 'not set') . "\n";

        return 0;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $options
     */
    private static function dev(string $root, array $config, array $options): int
    {
        $entry = $root . '/public/index.php';
        if (!is_file($entry)) {
            fwrite(STDERR, 'error: public/index.php is missing in ' . $root . "\n");

            return 1;
        }

        $build = self::build($root, $config, ['check' => false, 'engine' => $options['engine']]);
        if ($build !== 0) {
            return $build;
        }

        $address = $options['host'] . ':' . $options['port'];
        $command = [PHP_BINARY, '-S', $address, '-t', $root . '/public', $entry];
        echo 'serving http://' . $address . " (Ctrl-C to stop)\n";

        $process = proc_open($command, [], $pipes, $root);
        if (!is_resource($process)) {
            fwrite(STDERR, "error: cannot start php -S\n");

            return 1;
        }

        $lastSignature = self::sourceSignature($root, $config);
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                proc_close($process);

                return (int) $status['exitcode'] === 0 ? 0 : 1;
            }

            usleep(500_000);
            $signature = self::sourceSignature($root, $config);
            if ($signature !== $lastSignature) {
                $lastSignature = $signature;
                echo "change detected, rebuilding...\n";
                $code = self::build($root, $config, ['check' => false, 'engine' => $options['engine']]);
                if ($code !== 0) {
                    echo "build failed; keeping the previous artifact\n";
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $options
     */
    private static function openapi(string $root, array $config, array $options): int
    {
        $result = (new Compiler($root, $config))->compile();
        if (!self::printDiagnostics($result)) {
            return 1;
        }

        $json = (new OpenApiEmitter($result->graph, $result->graph->config))->toJson();
        $output = $options['output'];
        if (is_string($output) && $output !== '') {
            $directory = dirname($output);
            if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
                fwrite(STDERR, 'error: cannot create ' . $directory . "\n");

                return 1;
            }
            if (file_put_contents($output, $json) === false) {
                fwrite(STDERR, 'error: cannot write ' . $output . "\n");

                return 1;
            }
            echo 'wrote ' . $output . "\n";

            return 0;
        }

        echo $json;

        return 0;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $options
     */
    private static function serve(string $root, array $config, array $options): int
    {
        $module = $config['app_module'] ?? null;
        if (!is_string($module) || $module === '') {
            fwrite(STDERR, "error: config/app.php must set 'app_module' for stride serve\n");

            return 2;
        }

        $host = (string) $options['host'];
        $port = (int) $options['port'];
        $workers = (int) $options['workers'];
        echo 'stride worker (experimental) http://' . $host . ':' . $port . ' workers=' . $workers . " (Ctrl-C to stop)\n";

        try {
            Application::create($module, root: $root)->serve(host: $host, port: $port, workers: $workers);
        } catch (Throwable $error) {
            fwrite(STDERR, 'error: ' . $error->getMessage() . "\n");

            return 1;
        }
    }

    /** @param array<string, mixed> $config */
    private static function sourceSignature(string $root, array $config): string
    {
        $paths = (array) ($config['paths'] ?? ['app']);
        $directories = [$root . '/config'];
        foreach ($paths as $path) {
            $directories[] = str_starts_with((string) $path, '/') ? (string) $path : $root . '/' . ltrim((string) $path, '/');
        }

        $entries = [];
        foreach ($directories as $directory) {
            if (!is_dir($directory)) {
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $entries[] = $file->getPathname() . ':' . $file->getMTime() . ':' . $file->getSize();
                }
            }
        }
        sort($entries);

        return sha1(implode("\n", $entries));
    }

    /** @return array<string, string> */
    private static function artifacts(CompilationResult $result): array
    {
        return [
            'app.php' => $result->appFile,
            'routes.json' => $result->routesJson,
            'manifest.php' => $result->manifestFile,
            'preload.php' => $result->preloadFile,
        ];
    }

    private static function printDiagnostics(CompilationResult $result): bool
    {
        foreach ($result->diagnostics->all() as $diagnostic) {
            fwrite(STDERR, $diagnostic->format() . "\n");
        }

        return !$result->diagnostics->hasErrors();
    }

    private static function countKind(Graph $graph, string $kind): int
    {
        $count = 0;
        foreach ($graph->services as $service) {
            if ($service->kind === $kind) {
                $count++;
            }
        }

        return $count;
    }

    /** @return list<ServiceDefinition> */
    private static function constructionOrder(Graph $graph): array
    {
        $visited = [];
        $order = [];
        $visit = function (string $class) use (&$visit, &$visited, &$order, $graph): void {
            if (isset($visited[$class])) {
                return;
            }
            $visited[$class] = true;
            $service = $graph->services[$class] ?? null;
            if ($service === null) {
                return;
            }
            foreach ($service->dependencies as $dependency) {
                if ($dependency->kind !== 'service') {
                    continue;
                }
                $target = $graph->services[$dependency->target] ?? null;
                if ($target !== null && $target->isWorker() && !$target->lazy) {
                    $visit($target->class);
                }
            }
            $order[] = $service;
        };

        $services = $graph->services;
        ksort($services);
        foreach ($services as $service) {
            if ($service->isWorker() && !$service->lazy) {
                $visit($service->class);
            }
        }
        foreach ($services as $service) {
            if ($service->isWorker() && $service->lazy) {
                $order[] = $service;
            }
        }
        foreach ($services as $service) {
            if (!$service->isWorker()) {
                $order[] = $service;
            }
        }

        return $order;
    }

    private static function size(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }

        return number_format($bytes / 1024, 1) . ' kB';
    }

    private static function relative(string $root, string $file): string
    {
        $root = rtrim($root, '/') . '/';

        return str_starts_with($file, $root) ? substr($file, strlen($root)) : $file;
    }

    private static function unknown(string $command): int
    {
        fwrite(STDERR, "error: unknown command '" . $command . "'\n");
        self::help();

        return 2;
    }

    private static function help(): void
    {
        $version = Version::VERSION;

        echo <<<TEXT
        stride $version

        Usage: stride <command> [options]

        Commands:
          build             Compile the app and write var/cache/stride
          check             Validate the graph and print diagnostics
          routes            List compiled routes
          routes --json     Print the machine-readable route table
          graph --boot      Print construction order, scope and lazy edges
          dev               Build and serve with php -S, rebuilding on change
          serve             Serve with the experimental native worker (needs the stride extension)
          openapi           Emit a deterministic OpenAPI 3.1 document from the graph
          doctor            Report PHP, opcache, artifact and permissions

        Options:
          --root <dir>      Application root (default: current directory)
          --engine <name>   php, auto or native (default: auto)
          --check           With build: fail if the artifact is stale
          --host <host>     With dev/serve: listen host (default: 127.0.0.1)
          --port <port>     With dev/serve: listen port (default: 8080)
          --workers <n>     With serve: worker processes (default: 1)
          --output <file>   With openapi: write to file instead of stdout
        TEXT;
        echo "\n";
    }
}
