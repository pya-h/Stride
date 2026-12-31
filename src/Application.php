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
     * Experimental worker mode: boot once, then serve from the native loop.
     *
     * With `$workers > 1` the calling process forks supervisors: each child
     * binds the same port with SO_REUSEPORT and runs its own copy of this app
     * (fork inherits the already-built singletons; nothing is shared after
     * the fork). The parent forwards SIGTERM/SIGINT to the children and exits
     * when the last one does. Returns never: shutdown exits the process.
     *
     * @throws \InvalidArgumentException on an invalid port or worker count
     * @throws \RuntimeException when the stride extension (or ext-pcntl for
     *         multiple workers) is unavailable; FPM and `php -S` still work
     */
    public function serve(string $host = '0.0.0.0', int $port = 8080, int $workers = 1): never
    {
        if ($port < 0 || $port > 65535) {
            throw new \InvalidArgumentException('Port must be between 0 and 65535.');
        }
        if ($workers < 1) {
            throw new \InvalidArgumentException('Workers must be at least 1.');
        }
        if (!extension_loaded('stride') || !class_exists('Stride\\Rt\\Server', false)) {
            throw new \RuntimeException(
                'Worker mode needs the native stride extension; build it under ext/ and load it with '
                . '-d extension=..., or use FPM / php -S instead (see ext/README.md).',
            );
        }
        if ($workers > 1 && (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid') || !function_exists('pcntl_signal'))) {
            throw new \RuntimeException('Worker mode with more than one worker needs ext-pcntl.');
        }

        $handler = $this->workerHandler();
        $options = $this->workerOptions();

        if ($workers === 1) {
            \Stride\Rt\Server::run($handler, $host, $port, $options);
            exit(0);
        }

        $children = [];
        for ($i = 0; $i < $workers; $i++) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                foreach ($children as $child) {
                    posix_kill($child, SIGTERM);
                }
                throw new \RuntimeException('pcntl_fork failed; worker mode cannot start.');
            }
            if ($pid === 0) {
                try {
                    \Stride\Rt\Server::run($handler, $host, $port, $options);
                } catch (Throwable $error) {
                    fwrite(STDERR, 'stride worker failed: ' . $error->getMessage() . "\n");
                    exit(1);
                }
                exit(0);
            }
            $children[] = $pid;
        }

        $shutdown = false;
        $failed = false;
        pcntl_async_signals(true);
        $forward = function (int $signal) use (&$children, &$shutdown): void {
            $shutdown = true;
            foreach ($children as $child) {
                posix_kill($child, $signal);
            }
        };
        pcntl_signal(SIGTERM, $forward);
        pcntl_signal(SIGINT, $forward);

        $remaining = count($children);
        while ($remaining > 0) {
            $status = 0;
            // WNOHANG poll: a blocking waitpid never dispatches the PHP signal
            // handler (the syscall is restarted), so SIGTERM would be lost
            $pid = pcntl_waitpid(-1, $status, WNOHANG);
            if ($pid <= 0) {
                usleep(10_000);
                continue;
            }
            $remaining--;
            $children = array_values(array_filter($children, static fn (int $child): bool => $child !== $pid));
            if (!$shutdown && (!pcntl_wifexited($status) || pcntl_wexitstatus($status) !== 0)) {
                // a worker died on its own: stop the rest so an orchestrator
                // restarts the whole service instead of a shrinking pool
                $failed = true;
                $shutdown = true;
                foreach ($children as $child) {
                    posix_kill($child, SIGTERM);
                }
            }
        }

        exit($failed ? 1 : 0);
    }

    /** @return Closure(array<string, mixed>): array{0: int, 1: list<array{0: string, 1: string}>, 2: string} */
    private function workerHandler(): Closure
    {
        return function (array $request): array {
            try {
                $query = [];
                $queryString = (string) ($request['query_string'] ?? '');
                if ($queryString !== '') {
                    parse_str($queryString, $query);
                }

                $headers = [];
                $rawHeaders = $request['headers'] ?? [];
                if (is_array($rawHeaders)) {
                    foreach ($rawHeaders as $name => $value) {
                        if (is_string($name) && is_scalar($value)) {
                            $headers[$name] = (string) $value;
                        }
                    }
                }

                $internal = new Request(
                    method: (string) ($request['method'] ?? 'GET'),
                    path: (string) ($request['path'] ?? '/'),
                    query: $query,
                    headers: $headers,
                    body: (string) ($request['body'] ?? ''),
                    remoteIp: (string) ($request['remote_addr'] ?? ''),
                    headersNormalized: true,
                );
                $response = $this->handle($internal);

                // worker mode is buffered: a stream body is drained (and
                // chunk-validated) before the native loop writes anything
                $body = $response->bufferedBody();

                $pairs = [];
                foreach ($response->headers as $name => $value) {
                    $pairs[] = [(string) $name, $value];
                }

                return [$response->status, $pairs, $body];
            } catch (Throwable $error) {
                error_log('stride worker request failed: ' . $error->getMessage());

                return [500, [['content-type', 'text/plain; charset=utf-8']], "500 Internal Server Error\n"];
            }
        };
    }

    /** @return array<string, int> */
    private function workerOptions(): array
    {
        $int = fn (string $key, int $default): int => $this->configInt($key, $default);
        $maxBody = $int('http.max_body_bytes', 1_048_576);

        return [
            'max_header_bytes' => $int('worker.max_header_bytes', 16_384),
            'max_headers' => $int('worker.max_headers', 100),
            'max_body_bytes' => $maxBody > 0 ? $maxBody : PHP_INT_MAX,
            'read_timeout_ms' => $int('worker.read_timeout_ms', 30_000),
            'write_timeout_ms' => $int('worker.write_timeout_ms', 30_000),
        ];
    }

    private function configInt(string $key, int $default): int
    {
        $value = $this->config->get($key, $default);

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : $default);
    }
}
