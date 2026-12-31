<?php

declare(strict_types=1);

namespace Stride\Cli;

use DateTimeImmutable;
use InvalidArgumentException;
use Stride\Application;
use Stride\Compiler\CompilationResult;
use Stride\Compiler\Compiler;
use Stride\Compiler\EnvGenerator;
use Stride\Compiler\GeneratedArtifacts;
use Stride\Compiler\Graph;
use Stride\Compiler\OpenApiEmitter;
use Stride\Compiler\ProjectAutoloader;
use Stride\Compiler\ServiceDefinition;
use Stride\Compiler\TypeName;
use Stride\Config\Env;
use Stride\Config\EnvFile;
use Stride\Engine\Engines;
use Stride\Engine\NativeEngine;
use Stride\Scheduler\Scheduler;
use Stride\Scheduler\ScheduleStore;
use Stride\Version\Version;
use Throwable;

/**
 * @phpstan-type CliOptions array{command: ?string, argument: ?string, root: ?string, check: bool, json: bool, boot: bool, force: bool, incremental: bool, once: bool, engine: ?string, runtime: ?string, host: string, port: int, workers: int, task_workers: ?int, max_coroutines: ?int, max_requests: ?int, max_rss_bytes: ?int, output: ?string, path: ?string, array: bool, openapi: ?string, namespace: ?string, target: ?string, mode: ?string, queue: string, sleep: int, max_jobs: ?int, lease: int, concurrency: int, error: ?string}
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
        if ($command === 'new') {
            return self::newProject($parsed['argument'], $parsed['force'], getcwd() ?: '.');
        }

        $root = $parsed['root'] ?? (getcwd() ?: '.');
        $root = realpath($root) ?: $root;
        $root = rtrim($root, '/');

        Env::load($root);

        // Help is always reachable, even with a broken config file.
        if ($command === 'help') {
            return self::help(self::tryLoadConfig($root));
        }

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

        $builtin = match ($command) {
            'build' => fn (): int => self::build($root, $config, $parsed),
            'check' => fn (): int => self::check($root, $config),
            'routes' => fn (): int => self::routes($root, $config, $parsed),
            'graph' => fn (): int => self::graph($root, $config, $parsed),
            'doctor' => fn (): int => self::doctor($root, $config),
            'dev' => fn (): int => self::dev($root, $config, $parsed),
            'serve' => fn (): int => self::serve($root, $config, $parsed),
            'schedule:work' => fn (): int => self::scheduleWork($root, $config),
            'openapi' => fn (): int => self::openapi($root, $config, $parsed),
            'env:gen' => fn (): int => self::envGen($root, $config, $parsed),
            'config:dump' => fn (): int => self::configDump($config, $parsed),
            'why' => fn (): int => self::why($root, $config, $parsed),
            default => null,
        };
        if ($builtin !== null) {
            return $builtin();
        }

        foreach (self::commandProviders($config) as $provider) {
            foreach ($provider->commands() as $entry) {
                if (($entry['name'] ?? null) === $command) {
                    return $provider->handle($command, $root, $config, $parsed);
                }
            }
        }

        return self::unknown($command, $config);
    }

    /**
     * Load config/app.php best-effort: help must work without a valid config.
     *
     * @return array<string, mixed>
     */
    private static function tryLoadConfig(string $root): array
    {
        $configFile = $root . '/config/app.php';
        if (!is_file($configFile)) {
            return [];
        }

        try {
            $config = require $configFile;
        } catch (Throwable) {
            return [];
        }

        return is_array($config) ? $config : [];
    }

    /**
     * @param list<string> $args
     * @return CliOptions
     */
    private static function parse(array $args): array
    {
        $result = [
            'command' => null,
            'argument' => null,
            'root' => null,
            'check' => false,
            'json' => false,
            'boot' => false,
            'force' => false,
            'incremental' => false,
            'once' => false,
            'engine' => null,
            'runtime' => null,
            'host' => '127.0.0.1',
            'port' => 8080,
            'workers' => 1,
            'task_workers' => null,
            'max_coroutines' => null,
            'max_requests' => null,
            'max_rss_bytes' => null,
            'output' => null,
            'path' => null,
            'array' => false,
            'openapi' => null,
            'namespace' => null,
            'target' => null,
            'mode' => null,
            'queue' => 'default',
            'sleep' => 1,
            'max_jobs' => null,
            'lease' => 60,
            'concurrency' => 1,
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
            if ($arg === '--force') {
                $result['force'] = true;
                continue;
            }
            if ($arg === '--incremental') {
                $result['incremental'] = true;
                continue;
            }
            if ($arg === '--once') {
                $result['once'] = true;
                continue;
            }
            if ($arg === '--array') {
                $result['array'] = true;
                continue;
            }
            if (in_array($arg, ['-h', '--help'], true)) {
                $result['command'] = 'help';
                continue;
            }
            if ($arg === '--root' || $arg === '--engine' || $arg === '--runtime' || $arg === '--host' || $arg === '--port' || $arg === '--workers' || $arg === '--task-workers' || $arg === '--max-coroutines' || $arg === '--max-requests' || $arg === '--max-rss-bytes' || $arg === '--output' || $arg === '--out' || $arg === '--path' || $arg === '--openapi' || $arg === '--namespace' || $arg === '--target' || $arg === '--mode' || $arg === '--queue' || $arg === '--sleep' || $arg === '--max-jobs' || $arg === '--lease' || $arg === '--concurrency') {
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
                if ($result['argument'] !== null) {
                    $result['error'] = 'unexpected argument ' . $arg;

                    return $result;
                }
                $result['argument'] = $arg;
                continue;
            }
            $result['command'] = $arg;
        }

        if ($result['argument'] !== null && !in_array($result['command'], ['why', 'new'], true) && !str_contains((string) $result['command'], ':')) {
            $result['error'] = 'unexpected argument ' . $result['argument'];
        }

        if ($result['port'] < 1 || $result['port'] > 65535) {
            $result['error'] = 'port must be between 1 and 65535';
        }
        if ($result['workers'] < 1) {
            $result['error'] = 'workers must be at least 1';
        }
        if ($result['task_workers'] !== null && $result['task_workers'] < 0) {
            $result['error'] = 'task-workers must be zero or greater';
        }
        if ($result['max_coroutines'] !== null && $result['max_coroutines'] < 1) {
            $result['error'] = 'max-coroutines must be at least 1';
        }
        if ($result['max_requests'] !== null && $result['max_requests'] < 0) {
            $result['error'] = 'max-requests must be zero or greater';
        }
        if ($result['max_rss_bytes'] !== null && $result['max_rss_bytes'] < 0) {
            $result['error'] = 'max-rss-bytes must be zero or greater';
        }
        if ($result['runtime'] !== null && !in_array($result['runtime'], \Stride\Server\ServerRuntimes::VALID_NAMES, true)) {
            $result['error'] = '--runtime must be one of: ' . implode(', ', \Stride\Server\ServerRuntimes::VALID_NAMES);
        }
        if ($result['sleep'] < 1) {
            $result['error'] = 'sleep must be at least 1 second';
        }
        if ($result['max_jobs'] !== null && $result['max_jobs'] < 1) {
            $result['error'] = 'max-jobs must be at least 1';
        }
        if ($result['lease'] < 1) {
            $result['error'] = 'lease must be at least 1 second';
        }
        if ($result['concurrency'] < 1) {
            $result['error'] = 'concurrency must be at least 1';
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
            case 'runtime':
                $result['runtime'] = strtolower($value);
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
            case 'task-workers':
                $result['task_workers'] = (int) $value;
                break;
            case 'max-coroutines':
                $result['max_coroutines'] = (int) $value;
                break;
            case 'max-requests':
                $result['max_requests'] = (int) $value;
                break;
            case 'max-rss-bytes':
                $result['max_rss_bytes'] = (int) $value;
                break;
            case 'output':
                $result['output'] = $value;
                break;
            case 'out':
                $result['output'] = $value;
                break;
            case 'path':
                $result['path'] = $value;
                break;
            case 'openapi':
                $result['openapi'] = $value;
                break;
            case 'namespace':
                $result['namespace'] = $value;
                break;
            case 'target':
                $result['target'] = $value;
                break;
            case 'mode':
                $result['mode'] = $value;
                break;
            case 'queue':
                $result['queue'] = $value;
                break;
            case 'sleep':
                $result['sleep'] = (int) $value;
                break;
            case 'max-jobs':
                $result['max_jobs'] = (int) $value;
                break;
            case 'lease':
                $result['lease'] = (int) $value;
                break;
            case 'concurrency':
                $result['concurrency'] = (int) $value;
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
        $fingerprint = null;
        if (($options['incremental'] ?? false)) {
            // Generator-owned files are outputs: exclude them from the
            // source fingerprint (their content is verified via the
            // fingerprint's artifact hashes).
            $fingerprint = self::sourceFingerprint($root, $config, GeneratedArtifacts::load($root));
            if (self::fingerprintMatches($root, $fingerprint['hash'])) {
                echo "incremental: sources unchanged, skipping compile\n";

                return 0;
            }
        }

        $result = (new Compiler($root, $config))->compile();
        if (!self::printDiagnostics($result)) {
            return 1;
        }

        $files = self::artifacts($result);

        if ($options['check']) {
            $stale = [];
            foreach ($files as $name => $content) {
                $path = $root . '/' . $name;
                if (!is_file($path) || file_get_contents($path) !== $content) {
                    $stale[] = $name;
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
            $path = $root . '/' . $name;
            $parent = dirname($path);
            if (!is_dir($parent) && !mkdir($parent, 0777, true) && !is_dir($parent)) {
                fwrite(STDERR, 'error: cannot create ' . $parent . "\n");

                return 1;
            }
            $temporary = $path . '.tmp.' . getmypid();
            if (file_put_contents($temporary, $content) === false || !rename($temporary, $path)) {
                @unlink($temporary);
                fwrite(STDERR, 'error: cannot write ' . $path . "\n");

                return 1;
            }
            @chmod($path, 0644);
        }

        // Record the generated output paths so later builds exclude them as
        // inputs and can prune outputs that no longer exist.
        $previousGenerated = GeneratedArtifacts::load($root);
        $currentGenerated = array_keys($result->extraArtifacts);
        GeneratedArtifacts::pruneObsolete($root, $previousGenerated, $currentGenerated);
        if (!GeneratedArtifacts::save($root, $currentGenerated)) {
            fwrite(STDERR, 'error: cannot write ' . $directory . '/generated.json' . "\n");

            return 1;
        }

        // The fingerprint excludes generator outputs: they are verified as
        // artifact hashes instead, so regenerating identical output does
        // not force another rebuild.
        $fingerprint = self::sourceFingerprint($root, $config, array_merge($previousGenerated, $currentGenerated));
        $fingerprint['artifacts'] = [];
        foreach ($files as $name => $content) {
            $fingerprint['artifacts'][$name] = sha1($content);
        }
        ksort($fingerprint['artifacts']);

        if (@file_put_contents(
            $directory . '/build-fingerprint.json',
            json_encode($fingerprint, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        ) === false) {
            fwrite(STDERR, 'error: cannot write ' . $directory . '/build-fingerprint.json' . "\n");

            return 1;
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
            echo '  wrote ' . $name . ' (' . self::size(strlen($content)) . ")\n";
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

            $modules = $graph->modules;
            ksort($modules);
            echo "\nmodules:\n";
            foreach ($modules as $module) {
                $line = '  ' . $module->class;
                if ($module->imports !== []) {
                    $line .= ' imports=[' . implode(', ', $module->imports) . ']';
                }
                if ($module->providers !== []) {
                    $line .= ' providers=[' . implode(', ', $module->providers) . ']';
                }
                if ($module->controllers !== []) {
                    $line .= ' controllers=[' . implode(', ', $module->controllers) . ']';
                }
                if ($module->exports !== []) {
                    $line .= ' exports=[' . implode(', ', $module->exports) . ']';
                }
                echo $line . "\n";
            }

            $services = $graph->services;
            ksort($services);
            echo "\nproviders:\n";
            foreach ($services as $service) {
                $dependencies = [];
                foreach ($service->dependencies as $dependency) {
                    if ($dependency->kind === 'service') {
                        $dependencies[] = $dependency->type === $dependency->target
                            ? $dependency->type
                            : $dependency->type . ' as ' . $dependency->target;
                    }
                }
                echo '  ' . $service->class . ($dependencies === [] ? '' : ' <- ' . implode(', ', $dependencies)) . "\n";
            }

            echo "\nuse --boot for construction order\n";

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

        // Optional packages are report-only here: a missing driver or a stale
        // generated client is a hint, never a fatal error.
        $drivers = extension_loaded('PDO') ? \PDO::getAvailableDrivers() : [];
        echo '  pdo drivers: ' . ($drivers === [] ? 'none' : implode(', ', $drivers)) . "\n";
        echo '  orm client: ' . self::doctorOrmClient($root, $config) . "\n";
        echo '  env: ' . self::doctorEnvKeys($root) . "\n";

        return 0;
    }

    private static function doctorEnvKeys(string $root): string
    {
        $referenced = self::configEnvKeys($root);
        if ($referenced === []) {
            return 'ok';
        }

        $fromFile = array_fill_keys(EnvFile::keys($root . '/.env'), true);
        $missing = [];
        foreach ($referenced as $key) {
            if (isset($fromFile[$key])) {
                continue;
            }
            if (array_key_exists($key, $_ENV) || array_key_exists($key, $_SERVER)) {
                continue;
            }
            if (getenv($key) !== false) {
                continue;
            }
            $missing[] = $key;
        }
        if ($missing === []) {
            return 'ok';
        }

        return count($missing) . ' referenced key(s) missing (' . implode(', ', $missing) . ')';
    }

    /** @return list<string> */
    private static function configEnvKeys(string $root): array
    {
        $files = glob($root . '/config/*.php');
        if (!is_array($files)) {
            return [];
        }
        sort($files);

        $keys = [];
        foreach ($files as $file) {
            if (!is_file($file) || !is_readable($file)) {
                continue;
            }
            $source = @file_get_contents($file);
            if ($source === false) {
                continue;
            }
            try {
                foreach (self::envKeysInSource($source) as $key) {
                    $keys[$key] = true;
                }
            } catch (Throwable) {
                // A malformed config file must not abort the doctor report.
            }
        }

        $result = [];
        foreach (array_keys($keys) as $key) {
            $result[] = (string) $key;
        }
        sort($result);

        return $result;
    }

    /** @return list<string> */
    private static function envKeysInSource(string $source): array
    {
        $significant = [];
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $significant[] = $token;
            } else {
                $significant[] = $token;
            }
        }

        $keys = [];
        $count = count($significant);
        for ($i = 0; $i < $count; $i++) {
            $token = $significant[$i];
            if (!is_array($token)) {
                continue;
            }
            $name = strtolower($token[1]);
            $isEnv = $token[0] === T_STRING && $name === 'env';
            if ($token[0] === T_NAME_FULLY_QUALIFIED || $token[0] === T_NAME_QUALIFIED) {
                $isEnv = $name === '\\stride\\env' || $name === 'stride\\env';
            }
            if (!$isEnv) {
                continue;
            }
            $previous = $i > 0 ? $significant[$i - 1] : null;
            if (is_array($previous)
                && in_array($previous[0], [T_FUNCTION, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW], true)
            ) {
                continue;
            }
            if (($significant[$i + 1] ?? null) !== '(') {
                continue;
            }
            $argument = $significant[$i + 2] ?? null;
            if (!is_array($argument) || $argument[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            if (($significant[$i + 3] ?? null) !== ')') {
                continue;
            }
            $key = self::decodeEnvStringLiteral($argument[1]);
            if ($key !== null && $key !== '') {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    private static function decodeEnvStringLiteral(string $literal): ?string
    {
        if (strlen($literal) < 2) {
            return null;
        }
        $quote = $literal[0];
        if (($quote !== "'" && $quote !== '"') || $literal[-1] !== $quote) {
            return null;
        }
        $inner = substr($literal, 1, -1);
        if ($quote === "'") {
            return str_replace(['\\\\', "\\'"], ['\\', "'"], $inner);
        }

        return stripcslashes($inner);
    }

    /**
     * Report the generated ORM client's presence and whether app sources are
     * newer than it (a heuristic for a stale client).
     *
     * @param array<string, mixed> $config
     */
    private static function doctorOrmClient(string $root, array $config): string
    {
        $orm = $config['orm'] ?? null;
        $configured = is_array($orm);
        if (!$configured) {
            // The core must not name the optional ORM generator class, so
            // match by short name (ClientGenerator is the only generator
            // that emits a client).
            $generators = $config['generators'] ?? [];
            if (is_array($generators)) {
                foreach ($generators as $generator) {
                    if (is_string($generator) && str_ends_with($generator, '\\ClientGenerator')) {
                        $configured = true;

                        break;
                    }
                }
            }
        }
        if (!$configured) {
            return 'not configured';
        }

        $appNamespace = (string) ($config['namespace'] ?? 'App\\');
        if (!str_ends_with($appNamespace, '\\')) {
            $appNamespace .= '\\';
        }
        $clientClass = ltrim((string) ($orm['client_class'] ?? $appNamespace . 'Orm\\Client'), '\\');
        if (!str_starts_with($clientClass, $appNamespace)) {
            return 'skipped (' . $clientClass . ' is outside the app namespace)';
        }

        $autoloader = new ProjectAutoloader($root, $config);
        $clientFile = $autoloader->expectedFile($clientClass);
        if ($clientFile === null || !is_file($clientFile)) {
            $shown = $clientFile === null ? 'cannot resolve' : self::relative($root, $clientFile);
            return 'missing (' . $shown . ')';
        }

        $generatedAt = (int) filemtime($clientFile);
        $composerFile = $root . '/composer.json';
        foreach (self::sourceDirectories($root, $config) as $directory) {
            foreach (self::phpFilesUnder($directory) as $source) {
                if ((int) $source->getMTime() > $generatedAt) {
                    return 'present (' . self::relative($root, $clientFile) . '), may be stale: sources changed since generation';
                }
            }
        }
        if (is_file($composerFile) && (int) filemtime($composerFile) > $generatedAt) {
            return 'present (' . self::relative($root, $clientFile) . '), may be stale: sources changed since generation';
        }

        return 'present (' . self::relative($root, $clientFile) . ')';
    }

    /** @return list<\SplFileInfo> */
    private static function phpFilesUnder(string $directory): array
    {
        $files = [];
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $item) {
                if ($item instanceof \SplFileInfo && $item->isFile() && $item->getExtension() === 'php') {
                    $files[] = $item;
                }
            }
        } catch (\UnexpectedValueException) {
            // An unreadable subdirectory must not abort the doctor report.
        }

        return $files;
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

        $watch = self::inotifyStream($root, $config);
        $lastSignature = self::sourceSignature($root, $config);
        while (true) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                proc_close($process);

                return (int) $status['exitcode'] === 0 ? 0 : 1;
            }

            if ($watch !== null) {
                // inotify only wakes the loop early; the content-hash
                // signature below remains the source of truth for changes
                $read = [$watch];
                $write = null;
                $except = null;
                if (@stream_select($read, $write, $except, 0, 500_000) > 0) {
                    fread($watch, 8192);
                }
            } else {
                usleep(500_000);
            }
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
    private static function envGen(string $root, array $config, array $options): int
    {
        $pathOption = $options['path'] ?? null;
        $input = is_string($pathOption) && $pathOption !== ''
            ? self::resolvePath($root, $pathOption)
            : $root . '/.env';
        if (!is_file($input) || !is_readable($input)) {
            fwrite(STDERR, 'error: env file not found: ' . self::relative($root, $input) . "\n");

            return 1;
        }

        $values = EnvFile::parse($input);
        $source = self::relative($root, $input);
        $namespace = $config['namespace'] ?? 'App\\';
        if (!is_string($namespace) || trim($namespace, '\\') === '') {
            $namespace = 'App\\';
        }
        $arrayMode = (bool) ($options['array'] ?? false);
        try {
            $generator = EnvGenerator::fromValues($values);
            $content = $arrayMode
                ? $generator->arrayCode($source)
                : $generator->classCode($namespace, $source);
        } catch (InvalidArgumentException $error) {
            fwrite(STDERR, 'error: ' . $error->getMessage() . "\n");

            return 1;
        }

        $outOption = $options['output'] ?? null;
        $stdout = $outOption === '-';
        if ($stdout) {
            if (($options['check'] ?? false) === true) {
                fwrite(STDERR, "error: --check cannot be combined with --out -\n");

                return 2;
            }
            echo $content;

            return 0;
        }
        $output = is_string($outOption) && $outOption !== ''
            ? self::resolvePath($root, $outOption)
            : $root . '/config/env.php';
        $relativeOutput = self::relative($root, $output);
        if (($options['check'] ?? false) === true) {
            $current = is_file($output) ? file_get_contents($output) : false;
            if ($current !== $content) {
                fwrite(STDERR, 'artifact is stale: ' . $relativeOutput . "\n");

                return 1;
            }
            echo "up to date\n";

            return 0;
        }

        $directory = dirname($output);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            fwrite(STDERR, 'error: cannot create ' . self::relative($root, $directory) . "\n");

            return 1;
        }
        $temporary = $output . '.tmp.' . getmypid();
        if (@file_put_contents($temporary, $content) === false || !@rename($temporary, $output)) {
            @unlink($temporary);
            fwrite(STDERR, 'error: cannot write ' . self::relative($root, $output) . "\n");

            return 1;
        }
        @chmod($output, 0644);

        echo 'wrote ' . $relativeOutput . ' (' . count($values) . " keys)\n";
        if (!$arrayMode) {
            $encoded = json_encode([$relativeOutput], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $snippet = is_string($encoded) ? $encoded : '["config/env.php"]';
            echo 'add to composer.json autoload:' . "\n";
            echo '  "classmap": ' . $snippet . "\n";
            echo 'then run: composer dump-autoload' . "\n";
        }

        return 0;
    }

    private static function resolvePath(string $root, string $path): string
    {
        if (str_starts_with($path, '/')
            || (strlen($path) >= 2 && preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1)
            || str_starts_with($path, '\\\\')
        ) {
            return $path;
        }

        return $root . '/' . $path;
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $options
     */
    private static function configDump(array $config, array $options): int
    {
        $masked = self::maskConfig($config);
        if (($options['json'] ?? false) === true) {
            $encoded = json_encode(
                $masked,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION,
            );
            if ($encoded === false) {
                fwrite(STDERR, 'error: cannot encode config as JSON' . "\n");

                return 1;
            }
            echo $encoded . "\n";

            return 0;
        }

        foreach (self::flattenConfig($masked) as $line) {
            echo $line . "\n";
        }

        return 0;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private static function maskConfig(array $config): array
    {
        $masked = [];
        foreach ($config as $key => $value) {
            if (is_string($key) && self::isSensitiveConfigKey($key)) {
                $masked[$key] = '***';
                continue;
            }
            $masked[$key] = is_array($value) ? self::maskConfig($value) : $value;
        }

        return $masked;
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    private static function flattenConfig(array $config, string $prefix = ''): array
    {
        $lines = [];
        foreach ($config as $key => $value) {
            $segment = (string) $key;
            $path = $prefix === '' ? $segment : $prefix . '.' . $segment;
            if (is_array($value)) {
                $lines[] = $path . ' = array(' . count($value) . ')';
                $lines = array_merge($lines, self::flattenConfig($value, $path));
                continue;
            }
            $lines[] = $path . ' = ' . self::formatConfigValue($value);
        }

        return $lines;
    }

    private static function isSensitiveConfigKey(string $key): bool
    {
        return preg_match('/secret|password|passwd|token|key|dsn|auth/i', $key) === 1;
    }

    private static function formatConfigValue(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === null) {
            return 'null';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        return get_debug_type($value);
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $options
     */
    private static function why(string $root, array $config, array $options): int
    {
        $argument = $options['argument'];
        if (!is_string($argument) || $argument === '') {
            fwrite(STDERR, "error: stride why needs a class name\n");

            return 2;
        }

        $result = (new Compiler($root, $config))->compile();
        if (!self::printDiagnostics($result)) {
            return 1;
        }
        $graph = $result->graph;

        $wanted = ltrim($argument, '\\');
        $candidates = [];
        foreach (array_keys($graph->services) as $class) {
            $candidates[$class] = true;
        }
        foreach (array_keys($graph->modules) as $class) {
            $candidates[$class] = true;
        }
        foreach ($graph->bindings as $interface => $impl) {
            $candidates[$interface] = true;
            $candidates[$impl] = true;
        }
        foreach (array_keys($graph->dtos) as $class) {
            $candidates[$class] = true;
        }
        foreach (array_keys($graph->discovered) as $class) {
            $candidates[$class] = true;
        }

        $matches = [];
        foreach (array_keys($candidates) as $class) {
            if ($class === $wanted || TypeName::short($class) === $wanted) {
                $matches[] = $class;
            }
        }
        if ($matches === []) {
            fwrite(STDERR, 'error: no class ' . $argument . " in the graph\n");

            return 1;
        }
        if (count($matches) > 1) {
            fwrite(STDERR, 'error: ' . $argument . ' is ambiguous; matches: ' . implode(', ', $matches) . "\n");

            return 1;
        }
        $class = $matches[0];
        $service = $graph->services[$class] ?? null;

        echo $class . "\n";
        if ($service !== null) {
            echo '  kind: ' . $service->kind . "\n";
            echo '  module: ' . $service->module . "\n";
            $scope = $service->scope === 'request' ? 'request (per request, first use)' : 'worker';
            $lazy = $service->lazy ? ($service->autoLazy ? 'lazy (auto_lazy)' : 'lazy (first use)') : 'eager (boot)';
            echo '  scope: ' . $scope . "\n";
            echo '  construction: ' . $lazy . "\n";
            if ($service->file !== null) {
                echo '  source: ' . self::relative($root, $service->file) . ($service->line !== null ? ':' . $service->line : '') . "\n";
            }
        } elseif (isset($graph->modules[$class])) {
            echo "  kind: module (metadata only, never constructed)\n";
        } elseif (isset($graph->bindings[$class])) {
            echo '  kind: interface, bound to ' . $graph->bindings[$class] . "\n";
        } elseif (in_array($class, $graph->bindings, true)) {
            $interface = array_search($class, $graph->bindings, true);
            echo '  kind: binding implementation for ' . $interface . "\n";
        } elseif (isset($graph->dtos[$class])) {
            echo "  kind: dto\n";
        } else {
            echo "  kind: discovered, but not reachable in this graph\n";
        }

        $consumers = [];
        foreach ($graph->services as $consumer) {
            foreach ($consumer->dependencies as $dependency) {
                if ($dependency->target === $class || $dependency->type === $class) {
                    $consumers[] = '  ' . $consumer->class . ' ($' . $dependency->parameter . ')';
                }
            }
        }
        foreach ($graph->routes as $route) {
            if ($route->controller === $class) {
                $consumers[] = '  route ' . $route->method . ' ' . $route->path . ' (' . $route->controller . '::' . $route->handler . ')';
            }
            foreach ($route->bindings as $binding) {
                if ($binding->provider === $class) {
                    $consumers[] = '  route ' . $route->method . ' ' . $route->path . ' handler parameter $' . $binding->parameter;
                }
            }
            if (in_array($class, $route->middleware, true)) {
                $consumers[] = '  route middleware on ' . $route->method . ' ' . $route->path;
            }
        }
        if (in_array($class, $graph->globalMiddleware, true)) {
            $consumers[] = '  global middleware';
        }

        echo "\n  injected by:\n";
        if ($consumers === []) {
            echo "    (nothing in this graph)\n";
        } else {
            foreach (array_values(array_unique($consumers)) as $consumer) {
                echo $consumer . "\n";
            }
        }

        if ($service !== null && $service->isWorker()) {
            $position = null;
            foreach (self::constructionOrder($graph) as $index => $entry) {
                if ($entry->class === $class) {
                    $position = $index + 1;
                    break;
                }
            }
            echo "\n  boot position: " . ($position === null ? 'not in eager boot order' : (string) $position) . "\n";
        }

        return 0;
    }

    private static function newProject(?string $argument, bool $force, string $cwd): int
    {
        if ($argument === null || $argument === '') {
            fwrite(STDERR, "error: stride new needs a target directory\n");

            return 2;
        }

        $isAbsolute = str_starts_with($argument, '/')
            || str_starts_with($argument, '//')
            || (strlen($argument) >= 2 && preg_match('/^[A-Za-z]:/', $argument) === 1);
        if ($isAbsolute) {
            $target = $argument;
        } else {
            $target = rtrim($cwd, '/\\') . '/' . $argument;
        }
        $trimmed = rtrim($target, '/\\');
        if ($trimmed !== '') {
            // Preserve a Windows drive root (C:\).
            if (preg_match('/^[A-Za-z]:$/', $trimmed) === 1) {
                $target = $trimmed . '/';
            } else {
                $target = $trimmed;
            }
        } else {
            $target = '/';
        }
        $skeleton = dirname(__DIR__, 2) . '/skeleton';
        if (!is_dir($skeleton)) {
            fwrite(STDERR, 'error: skeleton not found at ' . $skeleton . "\n");

            return 1;
        }
        if (is_file($target)) {
            fwrite(STDERR, 'error: target exists and is a file: ' . $target . "\n");

            return 1;
        }
        if (is_dir($target) && !$force) {
            $entries = array_values(array_diff((array) scandir($target), ['.', '..']));
            if ($entries !== []) {
                fwrite(STDERR, 'error: target is not empty: ' . $target . " (use --force to scaffold anyway)\n");

                return 2;
            }
        }
        if (!is_dir($target) && !mkdir($target, 0777, true) && !is_dir($target)) {
            fwrite(STDERR, 'error: cannot create ' . $target . "\n");

            return 1;
        }

        $count = 0;
        $copyErrors = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($skeleton, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $item) {
            $relative = substr($item->getPathname(), strlen($skeleton) + 1);
            if ($relative === 'var' || str_starts_with($relative, 'var/') || $relative === '.env') {
                continue;
            }
            $destination = $target . '/' . $relative;
            if ($item->isDir()) {
                if (!is_dir($destination)) {
                    mkdir($destination, 0777, true);
                }
                continue;
            }
            if (!is_dir(dirname($destination))) {
                mkdir(dirname($destination), 0777, true);
            }
            if (copy($item->getPathname(), $destination)) {
                $count++;
            } else {
                $copyErrors[] = $destination;
            }
        }
        if ($copyErrors !== []) {
            foreach ($copyErrors as $destination) {
                fwrite(STDERR, 'error: cannot copy ' . $destination . "\n");
            }

            return 1;
        }

        // Point the scaffold's path repository at this framework checkout so
        // `composer install` works before the framework is published anywhere.
        // The URL is relative to the generated composer.json, so the app stays
        // portable instead of embedding an absolute home directory.
        $composerFile = $target . '/composer.json';
        $decoded = is_file($composerFile) ? json_decode((string) file_get_contents($composerFile), true) : null;
        if (is_array($decoded) && isset($decoded['repositories']) && is_array($decoded['repositories'])) {
            // Resolve symlinks first: the relative URL is walked by Composer
            // from the real composer.json directory, and temporary or home
            // paths are often symlinked (macOS /var -> /private/var).
            $frameworkRoot = realpath(dirname(__DIR__, 2)) ?: dirname(__DIR__, 2);
            $resolvedTarget = realpath($target) ?: $target;
            foreach ($decoded['repositories'] as $index => $repository) {
                if (is_array($repository) && ($repository['type'] ?? null) === 'path') {
                    $decoded['repositories'][$index]['url'] = self::relativeDirectory($resolvedTarget, $frameworkRoot);
                }
            }
            try {
                $encoded = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            } catch (\JsonException $error) {
                fwrite(STDERR, 'error: cannot encode scaffolded composer.json: ' . $error->getMessage() . "\n");

                return 1;
            }
            if (@file_put_contents($composerFile, $encoded) === false) {
                fwrite(STDERR, 'error: cannot write ' . $composerFile . "\n");

                return 1;
            }
        }

        echo 'created ' . $target . ' (' . $count . " files)\n";
        echo "next steps:\n";
        echo '  cd ' . $argument . "\n";
        echo "  composer install\n";
        echo "  vendor/bin/stride build\n";
        echo "  vendor/bin/stride dev\n";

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
        $requestedRuntime = is_string($options['runtime'] ?? null) ? $options['runtime'] : null;

        try {
            $appConfig = new \Stride\Config\Config($config);
            $serverOptions = \Stride\Server\ServerOptions::fromConfig(
                $appConfig,
                host: $host,
                port: $port,
                workers: $workers,
                taskWorkers: is_int($options['task_workers'] ?? null) ? $options['task_workers'] : null,
                maxCoroutines: is_int($options['max_coroutines'] ?? null) ? $options['max_coroutines'] : null,
                maxRequests: is_int($options['max_requests'] ?? null) ? $options['max_requests'] : null,
                maxRssBytes: is_int($options['max_rss_bytes'] ?? null) ? $options['max_rss_bytes'] : null,
            );
            $configuredRuntime = $appConfig->get('server.runtime', $appConfig->get('async.runtime', 'auto'));
            $runtimeName = $requestedRuntime ?? (is_string($configuredRuntime) ? $configuredRuntime : 'auto');
            $runtime = \Stride\Server\ServerRuntimes::resolve($runtimeName);
            echo 'stride serve runtime=' . $runtime->name() . ' http://' . $host . ':' . $port . ' workers=' . $workers . " (Ctrl-C to stop)\n";

            Application::serveModule(
                appModule: $module,
                root: $root,
                host: $host,
                port: $port,
                workers: $workers,
                runtime: $runtime,
                options: $serverOptions,
            );
        } catch (Throwable $error) {
            fwrite(STDERR, 'error: ' . $error->getMessage() . "\n");

            return 1;
        }
    }

    /** @param array<string, mixed> $config */
    private static function scheduleWork(string $root, array $config): int
    {
        $module = $config['app_module'] ?? null;
        if (!is_string($module) || $module === '') {
            fwrite(STDERR, "error: config/app.php must set 'app_module' for schedule:work\n");

            return 2;
        }
        if (!is_dir($root . '/var/cache/stride')) {
            fwrite(STDERR, "error: compiled Stride artifact not found; run stride build first\n");

            return 1;
        }
        $schedulerConfig = $config['scheduler'] ?? [];
        if (!is_array($schedulerConfig)) {
            fwrite(STDERR, "error: scheduler configuration must be an array\n");

            return 2;
        }
        $timezoneName = $schedulerConfig['timezone'] ?? 'UTC';
        if (!is_string($timezoneName) || $timezoneName === '') {
            fwrite(STDERR, "error: scheduler.timezone must be a named timezone string\n");

            return 2;
        }
        $persistence = $schedulerConfig['persistence'] ?? 'local';
        if (!is_string($persistence) || !in_array($persistence, ['local', 'database'], true)) {
            fwrite(STDERR, "error: scheduler.persistence must be 'local' or 'database'\n");

            return 2;
        }
        $maxRetries = $schedulerConfig['retries'] ?? 0;
        if (!is_int($maxRetries) || $maxRetries < 0 || $maxRetries > 100) {
            fwrite(STDERR, "error: scheduler.retries must be an integer between 0 and 100\n");

            return 2;
        }
        $backoffSeconds = $schedulerConfig['backoff'] ?? [5, 30, 300];
        if (!is_array($backoffSeconds) || !array_is_list($backoffSeconds)) {
            fwrite(STDERR, "error: scheduler.backoff must be a list of non-negative integer seconds\n");

            return 2;
        }
        foreach ($backoffSeconds as $delay) {
            if (!is_int($delay) || $delay < 0) {
                fwrite(STDERR, "error: scheduler.backoff must be a list of non-negative integer seconds\n");

                return 2;
            }
        }
        $historyDays = $schedulerConfig['history_days'] ?? 90;
        if (!is_int($historyDays) || $historyDays < 1) {
            fwrite(STDERR, "error: scheduler.history_days must be a positive integer\n");

            return 2;
        }

        try {
            $timezone = Scheduler::timezone($timezoneName);
            $lockPath = $root . '/var/cache/stride/schedule-worker.lock';
            $lock = @fopen($lockPath, 'c');
            if ($lock === false) {
                throw new \RuntimeException('Unable to open scheduler lock file: ' . $lockPath);
            }
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                fclose($lock);
                fwrite(STDERR, "error: another schedule:work process holds this application's local scheduler lock\n");

                return 1;
            }
            $running = true;
            try {
                self::installScheduleSignalHandlers($running);
                $application = Application::create($module, root: $root);
                $tasks = $application->scheduledTasks();
                if ($tasks === []) {
                    fwrite(STDERR, "error: no compiled #[Every] methods found; register worker-scoped providers and rebuild\n");

                    return 1;
                }
                $store = null;
                if ($persistence === 'database') {
                    $resolvedStore = $application->resolveService(ScheduleStore::class);
                    if (!$resolvedStore instanceof ScheduleStore) {
                        throw new \RuntimeException(
                            'scheduler.persistence is database, but the compiled application does not provide '
                            . ScheduleStore::class . '. Bind it to Stride\\Db\\PdoScheduleStore and run schedule:install.',
                        );
                    }
                    $store = $resolvedStore;
                    $store->pruneCompletedBefore(
                        new DateTimeImmutable('-' . $historyDays . ' days', new \DateTimeZone('UTC')),
                    );
                } elseif ($maxRetries > 0) {
                    throw new \InvalidArgumentException('scheduler.retries requires scheduler.persistence = database.');
                }
                echo 'schedule worker started: ' . count($tasks) . ' tasks timezone=' . $timezone->getName() . " (Ctrl-C to stop)\n";
                (new Scheduler())->run($tasks, $timezone, static function () use (&$running): bool {
                    return $running;
                }, $store, $maxRetries, $backoffSeconds);
                echo "schedule worker stopped\n";
                return 0;
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        } catch (Throwable $error) {
            fwrite(STDERR, 'error: ' . $error->getMessage() . "\n");

            return 1;
        }
    }

    private static function installScheduleSignalHandlers(bool &$running): void
    {
        if (!function_exists('pcntl_async_signals') || !function_exists('pcntl_signal')) {
            return;
        }
        pcntl_async_signals(true);
        $stop = static function () use (&$running): void {
            $running = false;
        };
        pcntl_signal(SIGINT, $stop);
        pcntl_signal(SIGTERM, $stop);
    }

    /** @param array<string, mixed> $config */
    /** @var array<string, array{0: int, 1: int, 2: string}> path => [mtime, size, sha1] */
    private static array $sourceHashCache = [];

    /**
     * Non-blocking inotify stream watching the source directories, when the
     * extension is loaded. Null means the dev loop polls the hash signature.
     *
     * @param array<string, mixed> $config
     * @return resource|null
     */
    private static function inotifyStream(string $root, array $config)
    {
        if (!function_exists('inotify_init') || !function_exists('inotify_add_watch')) {
            return null;
        }

        $stream = @inotify_init();
        stream_set_blocking($stream, false);

        $mask = IN_MODIFY | IN_CREATE | IN_DELETE | IN_MOVED_FROM | IN_MOVED_TO | IN_MOVE_SELF | IN_DELETE_SELF;
        $watches = 0;
        foreach (self::sourceDirectories($root, $config) as $directory) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST,
            );
            $dirs = [$directory];
            foreach ($iterator as $item) {
                if ($item->isDir()) {
                    $dirs[] = $item->getPathname();
                }
            }
            foreach ($dirs as $dir) {
                if (@inotify_add_watch($stream, $dir, $mask) !== false) {
                    $watches++;
                }
            }
        }

        return $watches > 0 ? $stream : null;
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    private static function sourceDirectories(string $root, array $config): array
    {
        $paths = (array) ($config['paths'] ?? ['app']);
        $directories = [$root . '/config'];
        foreach ($paths as $path) {
            $directories[] = str_starts_with((string) $path, '/') ? (string) $path : $root . '/' . ltrim((string) $path, '/');
        }

        return array_values(array_filter($directories, static fn (string $directory): bool => is_dir($directory)));
    }

    private static function sourceFileHash(string $file): string
    {
        $mtime = (int) (filemtime($file) ?: 0);
        $size = (int) (filesize($file) ?: 0);
        $cached = self::$sourceHashCache[$file] ?? null;
        if ($cached !== null && $cached[0] === $mtime && $cached[1] === $size) {
            return $cached[2];
        }

        $hash = sha1_file($file) ?: '';
        self::$sourceHashCache[$file] = [$mtime, $size, $hash];

        return $hash;
    }

    /** @param array<string, mixed> $config */
    private static function sourceSignature(string $root, array $config): string
    {
        $entries = [];
        foreach (self::sourceDirectories($root, $config) as $directory) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    // content-hash keyed: touching a file without editing it is
                    // not a change, and edits are caught even within one mtime tick
                    $entries[] = $file->getPathname() . ':' . self::sourceFileHash($file->getPathname());
                }
            }
        }
        sort($entries);

        return sha1(implode("\n", $entries));
    }

    /**
     * Content fingerprint of everything that can change the artifact: source
     * files, config, composer autoload mapping, framework and PHP versions.
     *
     * @param array<string, mixed> $config
     * @param list<string> $ignored root-relative paths to exclude (generator outputs)
     * @return array{hash: string, version: string, php: string, files: array<string, string>}
     */
    private static function sourceFingerprint(string $root, array $config, array $ignored = []): array
    {
        $files = [];
        $ignoredSet = array_flip(array_filter($ignored, static fn (mixed $path): bool => is_string($path) && GeneratedArtifacts::isSafePath($path)));
        foreach (self::sourceDirectories($root, $config) as $directory) {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $path = $file->getPathname();
                    $relative = str_starts_with($path, $root . '/') ? substr($path, strlen($root) + 1) : $path;
                    if (isset($ignoredSet[$relative])) {
                        continue;
                    }

                    $files[$relative] = sha1_file($path) ?: '';
                }
            }
        }
        if (is_file($root . '/composer.json')) {
            $files['composer.json'] = sha1_file($root . '/composer.json') ?: '';
        }
        ksort($files);

        $engine = (string) ($config['engine'] ?? 'auto');

        return [
            'hash' => sha1((string) json_encode([Version::VERSION, PHP_VERSION, $engine, $files], JSON_THROW_ON_ERROR)),
            'version' => Version::VERSION,
            'php' => PHP_VERSION,
            'files' => $files,
        ];
    }

    private static function fingerprintMatches(string $root, string $hash): bool
    {
        $file = $root . '/var/cache/stride/build-fingerprint.json';
        if (!is_file($file)) {
            return false;
        }
        $decoded = json_decode((string) file_get_contents($file), true);
        if (!is_array($decoded) || ($decoded['hash'] ?? null) !== $hash) {
            return false;
        }
        $artifacts = $decoded['artifacts'] ?? null;
        if (!is_array($artifacts) || $artifacts === []) {
            return false;
        }

        foreach ($artifacts as $name => $expectedHash) {
            if (!is_string($name) || !GeneratedArtifacts::isSafePath($name) || !is_string($expectedHash)) {
                return false;
            }

            $path = $root . '/' . $name;
            if (!is_file($path) || (sha1_file($path) ?: '') !== $expectedHash) {
                return false;
            }
        }

        return true;
    }

    /**
     * All files a build writes, keyed by root-relative path: the four core
     * artifacts under var/cache/stride/ plus any generator artifacts.
     *
     * @return array<string, string>
     */
    private static function artifacts(CompilationResult $result): array
    {
        return array_merge([
            'var/cache/stride/app.php' => $result->appFile,
            'var/cache/stride/routes.json' => $result->routesJson,
            'var/cache/stride/manifest.php' => $result->manifestFile,
            'var/cache/stride/preload.php' => $result->preloadFile,
        ], $result->extraArtifacts);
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

    /**
     * Relative path from one directory to another. Handles POSIX, Windows
     * drive and UNC paths, mixed separators and non-normalized input
     * (".", ".."). When the roots differ (for example across drives) there
     * is no relative URL, so the absolute target path is returned.
     *
     * @param string $from
     * @param string $to
     */
    private static function relativeDirectory(string $from, string $to): string
    {
        [$fromRoot, $fromParts] = self::splitPath($from);
        [$toRoot, $toParts] = self::splitPath($to);

        if (strcasecmp($fromRoot, $toRoot) !== 0) {
            return rtrim($toRoot, '/') . '/' . implode('/', $toParts);
        }

        $common = 0;
        while (isset($fromParts[$common], $toParts[$common]) && $fromParts[$common] === $toParts[$common]) {
            $common++;
        }

        $parts = array_merge(
            array_fill(0, max(0, count($fromParts) - $common), '..'),
            array_slice($toParts, $common),
        );

        return $parts === [] ? '.' : implode('/', $parts);
    }

    /**
     * Split a path into a root ("C:", "//server/share", "/") and its
     * segments, normalizing backslashes, "." and "..".
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function splitPath(string $path): array
    {
        $normalized = str_replace('\\', '/', $path);
        $root = '';
        if (str_starts_with($normalized, '//')) {
            $segments = explode('/', ltrim($normalized, '/'));
            if (count($segments) >= 2 && $segments[0] !== '' && $segments[1] !== '') {
                $root = '//' . $segments[0] . '/' . $segments[1];
                $rest = implode('/', array_slice($segments, 2));
            } else {
                $root = '/';
                $rest = implode('/', $segments);
            }
        } elseif (preg_match('#^[A-Za-z]:/#', $normalized) === 1) {
            $root = substr($normalized, 0, 2);
            $rest = substr($normalized, 3);
        } elseif (str_starts_with($normalized, '/')) {
            $root = '/';
            $rest = substr($normalized, 1);
        } else {
            $root = '';
            $rest = $normalized;
        }

        $parts = [];
        foreach (explode('/', $rest) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts !== [] && end($parts) !== '..') {
                    array_pop($parts);
                } elseif ($root === '') {
                    $parts[] = '..';
                }

                continue;
            }

            $parts[] = $part;
        }

        return [$root, $parts];
    }

    private static function relative(string $root, string $file): string
    {
        $root = rtrim($root, '/') . '/';

        return str_starts_with($file, $root) ? substr($file, strlen($root)) : $file;
    }

    /**
     * @param array<string, mixed> $config
     * @return list<CommandProvider>
     */
    private static function commandProviders(array $config = []): array
    {
        $configured = $config['cli']['providers'] ?? [];
        if (!is_array($configured)) {
            return [];
        }
        $providers = [];
        foreach ($configured as $class) {
            if (!is_string($class) || $class === '' || !class_exists($class)) {
                continue;
            }
            $provider = new $class();
            if ($provider instanceof CommandProvider) {
                $providers[] = $provider;
            }
        }

        return $providers;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function unknown(string $command, array $config = []): int
    {
        fwrite(STDERR, "error: unknown command '" . $command . "'\n");
        self::help($config);

        return 2;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function help(array $config = []): int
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
          graph             Print modules and provider dependencies
          graph --boot      Print construction order, scope and lazy edges
          why <class>       Explain registration, injection sites and boot position
          new <dir>         Scaffold a project from the bundled skeleton
          dev               Build and serve with php -S, rebuilding on change
          serve             Serve with a long-running runtime (auto, native, swoole or fiber)
          schedule:work     Run compiled #[Every] methods in a dedicated CLI worker
          openapi           Emit a deterministic OpenAPI 3.1 document from the graph
          env:gen           Generate typed env accessors from .env
          config:dump       Print the resolved config with sensitive keys masked
          doctor            Report PHP, opcache, artifact and permissions
        TEXT;
        echo "\n";

        $extra = [];
        foreach (self::commandProviders($config) as $provider) {
            foreach ($provider->commands() as $entry) {
                $name = $entry['name'] ?? '';
                $description = $entry['description'] ?? '';
                if (is_string($name) && $name !== '' && is_string($description)) {
                    $extra[] = [$name, $description];
                }
            }
        }
        if ($extra !== []) {
            echo "\nPackage commands:\n";
            foreach ($extra as [$name, $description]) {
                echo '  ' . str_pad($name, 18) . $description . "\n";
            }
        }

        echo <<<TEXT

        Options:
          --root <dir>      Application root (default: current directory)
          --engine <name>   php, auto or native (default: auto)
          --check           With build/env:gen: fail if the artifact is stale
          --json            With routes/config:dump: emit machine-readable JSON
          --host <host>     With dev/serve: listen host (default: 127.0.0.1)
          --port <port>     With dev/serve: listen port (default: 8080)
          --workers <n>     With serve: worker processes (default: 1)
          --runtime <name>  With serve: auto, native, swoole or fiber (default: auto)
          --task-workers <n> With serve: offload task worker count (default: 0)
          --max-coroutines <n> With serve: max concurrent coroutines (default: 10000)
          --max-requests <n> With serve: recycle worker after n requests (0 = unlimited)
          --max-rss-bytes <n> With serve: recycle native worker after RSS reaches n bytes (0 = unlimited)
          --output <file>   With openapi: write to file instead of stdout
          --path <file>     With env:gen: env file (default: .env)
          --out <file>      With env:gen: output file (default: config/env.php; - for stdout)
          --openapi <file>  With http-client:generate: input OpenAPI document
          --namespace <ns>  With http-client:generate: generated PHP namespace
          --target <target> With http-client:generate: php or ts (default: php)
          --mode <mode>    With ts http-client:generate: fetch or axios (default: fetch)
          --array           With env:gen: emit a nested PHP array
          --force           With new: scaffold into a non-empty directory
          --incremental     With build: skip the compile when sources are unchanged
          --once            With queue:work: process at most one available job
          --queue <name>    With queue:work: queue name (default: default)
          --max-jobs <n>    With queue:work: stop after n jobs
          --concurrency <n> With queue:work: concurrent coroutine slots (default: 1)
          --sleep <seconds> With queue:work: idle polling delay (default: 1)
          --lease <seconds> With queue:work: job visibility lease (default: 60)
        TEXT;
        echo "\n";

        return 0;
    }
}
