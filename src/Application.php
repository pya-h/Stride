<?php

declare(strict_types=1);

namespace Stride;

use Closure;
use Stride\Config\Config;
use Stride\Config\Env;
use Stride\Http\DefaultExceptionHandler;
use Stride\Http\ExceptionHandler;
use Stride\Http\HttpException;
use Stride\Http\MiddlewareInterface;
use Stride\Http\Request;
use Stride\Http\Response;
use Stride\Kernel\AppRuntime;
use Stride\Kernel\Kernel;
use Stride\Kernel\Router;
use Throwable;

final class Application
{
    /** @var array<string, bool> */
    private static array $registeredAutoloaders = [];

    private Kernel $kernel;

    /** @var Closure(Request): Response */
    private Closure $pipeline;

    /** @param list<MiddlewareInterface> $globalMiddleware */
    private function __construct(
        private readonly AppRuntime $app,
        private readonly Config $config,
        Router $router,
        ExceptionHandler $exceptionHandler,
        array $globalMiddleware,
    ) {
        $this->kernel = new Kernel($app, $router, $exceptionHandler);

        $next = fn (Request $request): Response => $this->kernel->dispatch($request);
        foreach (array_reverse($globalMiddleware) as $middleware) {
            if (!$middleware instanceof MiddlewareInterface) {
                continue;
            }
            $previous = $next;
            $next = static fn (Request $request): Response => $middleware->handle($request, $previous);
        }
        $this->pipeline = $next;
    }

    public static function create(string $appModule, ?string $root = null): self
    {
        $root ??= getcwd() ?: '.';
        $root = rtrim($root, '/');
        Env::load($root);

        $configFile = $root . '/config/app.php';
        $configValues = is_file($configFile) ? require $configFile : [];
        if (!is_array($configValues)) {
            throw new \RuntimeException('config/app.php must return an array.');
        }

        self::registerProjectAutoloader($root, $configValues);

        $manifestFile = $root . '/var/cache/stride/manifest.php';
        if (!is_file($manifestFile)) {
            throw new \RuntimeException(
                'Stride artifact not found in ' . $root . '/var/cache/stride; run vendor/bin/stride build.',
            );
        }

        /** @var array<string, mixed> $manifest */
        $manifest = require $manifestFile;
        if (($manifest['app_module'] ?? null) !== $appModule) {
            throw new \RuntimeException(
                'Stride artifact was built for ' . (string) ($manifest['app_module'] ?? 'unknown') . ', not ' . $appModule . '; rebuild it.',
            );
        }

        $appFile = $root . '/var/cache/stride/' . (string) ($manifest['app_file'] ?? 'app.php');
        if (!is_file($appFile)) {
            throw new \RuntimeException('Stride app artifact is missing: ' . $appFile . '; rebuild it.');
        }
        require_once $appFile;

        $appClass = (string) $manifest['app_class'];
        if (!class_exists($appClass)) {
            throw new \RuntimeException('Stride artifact class is missing: ' . $appClass . '; rebuild it.');
        }

        $config = new Config($configValues);
        $app = $appClass::create($configValues);
        if (!$app instanceof AppRuntime) {
            throw new \RuntimeException('Stride artifact class is not an app runtime: ' . $appClass . '; rebuild it.');
        }

        $exceptionHandler = $app->exceptionHandler();
        if (!$exceptionHandler instanceof ExceptionHandler) {
            $exceptionHandler = new DefaultExceptionHandler($config->get('debug', false) === true);
        }

        return new self(
            app: $app,
            config: $config,
            router: $app->router(),
            exceptionHandler: $exceptionHandler,
            globalMiddleware: $app->globalMiddleware(),
        );
    }

    /**
     * Composer is the normal autoload path; this fallback keeps the repository
     * runnable without installing dependencies and uses no reflection.
     *
     * @param array<string, mixed> $config
     */
    private static function registerProjectAutoloader(string $root, array $config): void
    {
        if (is_file($root . '/vendor/autoload.php')) {
            require_once $root . '/vendor/autoload.php';

            return;
        }

        /** @var array<string, string> $prefixes */
        $prefixes = [];
        $composer = $root . '/composer.json';
        if (is_file($composer)) {
            $data = json_decode((string) file_get_contents($composer), true);
            if (is_array($data)) {
                foreach (['autoload', 'autoload-dev'] as $section) {
                    $map = $data[$section]['psr-4'] ?? [];
                    if (!is_array($map)) {
                        continue;
                    }
                    foreach ($map as $prefix => $directory) {
                        if (is_string($prefix) && is_string($directory)) {
                            $prefixes[rtrim($prefix, '\\') . '\\'] = str_starts_with($directory, '/')
                                ? rtrim($directory, '/')
                                : $root . '/' . trim($directory, '/');
                        }
                    }
                }
            }
        }

        $namespace = $config['namespace'] ?? null;
        $paths = (array) ($config['paths'] ?? ['app']);
        $appPath = (string) ($paths[0] ?? 'app');
        if (is_string($namespace) && $namespace !== '') {
            $prefixes[rtrim($namespace, '\\') . '\\'] = str_starts_with($appPath, '/')
                ? rtrim($appPath, '/')
                : $root . '/' . trim($appPath, '/');
        }
        if ($prefixes === []) {
            $prefixes['App\\'] = $root . '/app';
        }

        uksort($prefixes, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $key = $root . '|' . serialize($prefixes);
        if (isset(self::$registeredAutoloaders[$key])) {
            return;
        }
        self::$registeredAutoloaders[$key] = true;

        spl_autoload_register(static function (string $class) use ($prefixes): void {
            foreach ($prefixes as $prefix => $directory) {
                if (!str_starts_with($class, $prefix)) {
                    continue;
                }
                $file = $directory . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                if (is_file($file)) {
                    require $file;

                    return;
                }
            }
        });
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function handle(Request $request): Response
    {
        $limit = (int) $this->config->get('http.max_body_bytes', 1_048_576);
        if ($limit > 0 && strlen($request->body) > $limit) {
            return $this->kernel->renderError(
                new HttpException(413, 'Payload too large.', 'payload_too_large'),
                $request,
            );
        }

        try {
            return ($this->pipeline)($request);
        } catch (Throwable $error) {
            return $this->kernel->renderError($error, $request);
        }
    }

    public function run(): void
    {
        $this->handle(Request::fromGlobals())->send();
    }

    public function serve(string $host = '0.0.0.0', int $port = 8080, int $workers = 1): never
    {
        throw new \RuntimeException('Worker mode is experimental and not implemented in the PHP MVP.');
    }
}
