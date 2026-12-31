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

    /** @var (Closure(Request): Response)|null */
    private ?Closure $pipeline;

    private readonly int $maxBodyBytes;

    /** @param list<MiddlewareInterface> $globalMiddleware */
    private function __construct(
        private readonly AppRuntime $app,
        private readonly Config $config,
        Router $router,
        ExceptionHandler $exceptionHandler,
        array $globalMiddleware,
    ) {
        $this->kernel = new Kernel($app, $router, $exceptionHandler);
        $this->maxBodyBytes = (int) $config->get('http.max_body_bytes', 1_048_576);

        $layers = [];
        foreach (array_reverse($globalMiddleware) as $middleware) {
            if ($middleware instanceof MiddlewareInterface) {
                $layers[] = $middleware;
            }
        }
        if ($layers === []) {
            $this->pipeline = null;

            return;
        }

        $next = fn (Request $request): Response => $this->kernel->dispatch($request);
        foreach ($layers as $middleware) {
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

    public function eventBus(): ?\Stride\Events\EventBus
    {
        return $this->app->eventBus();
    }

    public function commandBus(): ?\Stride\Events\CommandBus
    {
        return $this->app->commandBus();
    }

    public function queryBus(): ?\Stride\Events\QueryBus
    {
        return $this->app->queryBus();
    }

    /** @internal queue workers resolve build-validated handler dependencies here. */
    public function resolveService(string $id): object
    {
        return $this->app->resolveService($id);
    }

    /** @return list<\Stride\Scheduler\ScheduleTask> */
    public function scheduledTasks(): array
    {
        return $this->app->scheduledTasks();
    }

    public function handle(Request $request): Response
    {
        if ($this->maxBodyBytes > 0 && strlen($request->body) > $this->maxBodyBytes) {
            $response = $this->kernel->renderError(
                new HttpException(413, 'Payload too large.', 'payload_too_large'),
                $request,
            );

            return $request->method === 'HEAD' ? $this->suppressHead($request, $response) : $response;
        }

        try {
            // The outer boundary applies HEAD suppression to every path,
            // including global middleware that throws before the kernel.
            $response = $this->pipeline !== null
                ? ($this->pipeline)($request)
                : $this->kernel->dispatch($request);
        } catch (Throwable $error) {
            $response = $this->kernel->renderError($error, $request);
        }

        // avoid autoloading async classes on sync routes that never touch them
        if (class_exists(\Stride\Async\SyncRuntime::class, false) && \Stride\Async\SyncRuntime::hasPendingDefers()) {
            try {
                \Stride\Async\SyncRuntime::flushPendingDefers();
            } catch (Throwable $error) {
                $response = $this->kernel->renderError($error, $request);
            }
        }
        if (class_exists(\Stride\Async\Context::class, false) && \Stride\Async\Context::hasAny()) {
            \Stride\Async\Context::clear();
        }

        return $request->method === 'HEAD' ? $this->suppressHead($request, $response) : $response;
    }

    private function suppressHead(Request $request, Response $response): Response
    {
        if ($request->method !== 'HEAD') {
            return $response;
        }

        $headers = $response->headers;
        // A buffered HEAD keeps the representation length a GET would
        // report; bodyless statuses and streamed responses have no body.
        $bodyless = ($response->status >= 100 && $response->status < 200)
            || in_array($response->status, [204, 205, 304], true);
        if ($response->stream === null && !$bodyless) {
            $headers['content-length'] = (string) strlen($response->body);
        }

        return new Response($response->status, $headers, '');
    }

    public function run(): void
    {
        $this->handle(Request::fromGlobals())->send();
    }

    /**
     * Long-running worker mode: boot once, then delegate to the resolved
     * ServerRuntime (Swoole/OpenSwoole coroutine server, native stride loop,
     * or optional Fiber server). Returns never: shutdown exits the process.
     *
     * @throws \InvalidArgumentException on invalid runtime name or server options
     * @throws \RuntimeException when the requested runtime (or ext-pcntl for
     *         multiple native workers) is unavailable; FPM and `php -S` still work
     */
    public function serve(
        string $host = '0.0.0.0',
        int $port = 8080,
        int $workers = 1,
        string|\Stride\Server\ServerRuntime|null $runtime = null,
        ?\Stride\Server\ServerOptions $options = null,
        ?\Stride\Server\WorkerLifecycle $lifecycle = null,
    ): never {
        $resolvedOptions = $options ?? \Stride\Server\ServerOptions::fromConfig(
            $this->config,
            host: $host,
            port: $port,
            workers: $workers,
        );

        if ($runtime instanceof \Stride\Server\ServerRuntime) {
            $serverRuntime = $runtime;
        } else {
            $configured = $this->config->get('server.runtime', $this->config->get('async.runtime', 'auto'));
            $requested = $runtime ?? (is_string($configured) ? $configured : 'auto');
            $serverRuntime = \Stride\Server\ServerRuntimes::resolve($requested);
        }

        $serverRuntime->serve(
            fn (Request $request): Response => $this->handle($request),
            $resolvedOptions,
            $lifecycle,
        );
    }

    /**
     * Post-fork worker entry point: validates artifacts before binding a port,
     * then boots Application::create() inside each worker's onWorkerStart() so
     * Option B factories see the active async runtime and never share sockets
     * across forked workers.
     *
     * @throws \InvalidArgumentException on invalid runtime name or server options
     * @throws \RuntimeException when artifacts or the requested runtime are unavailable
     */
    public static function serveModule(
        string $appModule,
        ?string $root = null,
        string $host = '0.0.0.0',
        int $port = 8080,
        int $workers = 1,
        string|\Stride\Server\ServerRuntime|null $runtime = null,
        ?\Stride\Server\ServerOptions $options = null,
        ?\Stride\Server\WorkerLifecycle $lifecycle = null,
    ): never {
        $root ??= getcwd() ?: '.';
        $root = rtrim($root, '/');
        Env::load($root);

        $configFile = $root . '/config/app.php';
        $configValues = is_file($configFile) ? require $configFile : [];
        if (!is_array($configValues)) {
            throw new \RuntimeException('config/app.php must return an array.');
        }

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

        $config = new Config($configValues);
        $resolvedOptions = $options ?? \Stride\Server\ServerOptions::fromConfig(
            $config,
            host: $host,
            port: $port,
            workers: $workers,
        );

        if ($runtime instanceof \Stride\Server\ServerRuntime) {
            $serverRuntime = $runtime;
        } else {
            $configured = $config->get('server.runtime', $config->get('async.runtime', 'auto'));
            $requested = $runtime ?? (is_string($configured) ? $configured : 'auto');
            $serverRuntime = \Stride\Server\ServerRuntimes::resolve($requested);
        }

        /** @var self|null $workerApp */
        $workerApp = null;
        $bootingLifecycle = new class ($workerApp, $appModule, $root, $lifecycle) implements \Stride\Server\WorkerLifecycle {
            public function __construct(
                private ?Application &$workerApp,
                private readonly string $appModule,
                private readonly string $root,
                private readonly ?\Stride\Server\WorkerLifecycle $inner,
            ) {}

            public function onWorkerStart(int $workerId): void
            {
                $this->workerApp = Application::create($this->appModule, root: $this->root);
                $this->inner?->onWorkerStart($workerId);
            }

            public function onWorkerStop(int $workerId): void
            {
                try {
                    $this->inner?->onWorkerStop($workerId);
                } finally {
                    $this->workerApp = null;
                }
            }
        };

        $serverRuntime->serve(
            static function (Request $request) use (&$workerApp, $appModule, $root): Response {
                $workerApp ??= self::create($appModule, root: $root);

                return $workerApp->handle($request);
            },
            $resolvedOptions,
            $bootingLifecycle,
        );
    }
}
