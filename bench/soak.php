<?php

declare(strict_types=1);

// Mixed concurrent soak (M7).
//
//   php bench/soak.php [--concurrency=32] [--total=100000] [--out=bench/results/<date>-soak]
//
// Serves the async fixture (Swoole coroutine runtime with PooledPdoDatabase
// and PooledRedisCache) and drives >= 100,000 mixed requests through
// curl_multi: health, SQL reads/writes/transactions, Redis round trips,
// expected errors, simulated waits, context isolation, client timeouts, and
// cancelled SSE streams. It asserts bounded steady-state PSS, zero leaked
// pool slots, no context bleed, and no orphan coroutines.

define('ASYNC_BENCH_LIB', true);
require dirname(__DIR__) . '/bench/async.php';

const SOAK_ROUTES = ['health', 'read', 'write', 'tx', 'cache', 'error', 'sim', 'context', 'timeout', 'sse'];
const SOAK_PSS_GROWTH_LIMIT_KIB = 4096;
const SOAK_SSE_TIMEOUT_MS = 250;
const SOAK_DRAIN_GRACE_MS = 750;

function soakSseWrite(CurlHandle $handle, string $data): int
{
    $chunks = $GLOBALS['soakSseChunks'][$handle] ?? [];
    $chunks[] = $data;
    $GLOBALS['soakSseChunks'][$handle] = $chunks;

    return strlen($data);
}

/** @return array{route: string, path: string, options: array<int, mixed>} */
function soakRouteFor(int $attempt): array
{
    $slot = $attempt % 100;
    $bounds = [
        'health' => [0, 5],
        'read' => [5, 20],
        'write' => [20, 35],
        'tx' => [35, 50],
        'cache' => [50, 60],
        'error' => [60, 65],
        'sim' => [65, 90],
        'context' => [90, 93],
        'timeout' => [93, 97],
        'sse' => [97, 100],
    ];
    $paths = [
        'health' => '/health',
        'read' => '/read',
        'write' => '/write',
        'tx' => '/tx',
        'cache' => '/cache',
        'error' => '/error',
        'sim' => '/sim?ms=20',
        'context' => '/context',
        'timeout' => '/sim?ms=400',
        'sse' => '/sse',
    ];

    foreach ($bounds as $route => [$from, $to]) {
        if ($slot >= $from && $slot < $to) {
            $options = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT_MS => 2000,
                CURLOPT_TIMEOUT_MS => $route === 'timeout' ? 40 : ($route === 'sse' ? SOAK_SSE_TIMEOUT_MS : 10000),
                CURLOPT_FORBID_REUSE => true,
            ];
            if ($route === 'sse') {
                $options[CURLOPT_WRITEFUNCTION] = 'soakSseWrite';
            }

            return ['route' => $route, 'path' => $paths[$route], 'options' => $options];
        }
    }

    throw new RuntimeException("invalid soak attempt: {$attempt}");
}

/**
 * @param list<int> $rootPids
 * @return array{counts: array<string, int>, issues: list<string>, pss_peak_kib: int}
 */
function soakLoad(string $baseUrl, int $concurrency, int $total, array $rootPids): array
{
    $multi = curl_multi_init();
    if ($multi === false) {
        throw new RuntimeException('cannot initialize curl multi handle');
    }

    $handles = [];
    $active = 0;
    $attempts = 0;
    $counts = array_fill_keys(SOAK_ROUTES, 0);
    $issues = [];
    $GLOBALS['soakSseChunks'] = new WeakMap();
    $pssPeakKiB = asyncBenchPssKiB($rootPids);
    $lastPssSample = hrtime(true);

    while ($attempts < $total || $active > 0) {
        while ($active < $concurrency && $attempts < $total) {
            $spec = soakRouteFor($attempts);
            $handle = curl_init($baseUrl . $spec['path']);
            if ($handle === false) {
                throw new RuntimeException("cannot initialize curl handle for {$spec['path']}");
            }
            curl_setopt_array($handle, $spec['options']);
            curl_multi_add_handle($multi, $handle);
            $handles[spl_object_id($handle)] = ['attempt' => $attempts, 'spec' => $spec, 'handle' => $handle];
            $active++;
            $attempts++;
        }

        if ($active === 0) {
            break;
        }

        do {
            $running = false;
            $code = curl_multi_exec($multi, $running);
            if ($code !== CURLM_OK && $code !== CURLM_CALL_MULTI_PERFORM) {
                throw new RuntimeException('curl_multi_exec failed');
            }
        } while ($code === CURLM_CALL_MULTI_PERFORM);

        $info = curl_multi_info_read($multi);
        while ($info !== false && $info !== null) {
            $handle = $info['handle'];
            $key = spl_object_id($handle);
            $entry = $handles[$key];
            $spec = $entry['spec'];
            $attempt = $entry['attempt'];
            $counts[$spec['route']]++;
            if ($info['result'] !== CURLE_OK) {
                $curlCode = (int) $info['result'];
                if (!($spec['route'] === 'timeout' && $curlCode === CURLE_OPERATION_TIMEDOUT)
                    && !($spec['route'] === 'sse' && $curlCode === CURLE_OPERATION_TIMEDOUT)) {
                    $issues[] = "attempt {$attempt}: unexpected curl error {$curlCode} for route {$spec['route']}";
                }
            } else {
                $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
                if ($spec['route'] === 'error' && $status !== 500) {
                    $issues[] = "attempt {$attempt}: route error expected HTTP 500, got {$status}";
                } elseif ($spec['route'] !== 'error' && $status !== 200) {
                    $issues[] = "attempt {$attempt}: route {$spec['route']} expected HTTP 200, got {$status}";
                }
                if ($spec['route'] === 'timeout' || $spec['route'] === 'sse') {
                    $issues[] = "attempt {$attempt}: route {$spec['route']} completed instead of being cancelled by its client timeout";
                }
                if ($spec['route'] === 'cache' || $spec['route'] === 'context') {
                    $body = json_decode((string) curl_multi_getcontent($handle), true);
                    $expected = $spec['route'] === 'cache' ? 'ok' : 'isolated';
                    if (!is_array($body) || ($body[$expected] ?? false) !== true) {
                        $issues[] = "attempt {$attempt}: route {$spec['route']} did not confirm {$expected}";
                    }
                }
            }

            if ($spec['route'] === 'sse') {
                $data = implode('', $GLOBALS['soakSseChunks'][$handle] ?? []);
                if (!str_contains($data, 'data: chunk 1')) {
                    $issues[] = "attempt {$attempt}: sse client captured no first chunk";
                }
                unset($GLOBALS['soakSseChunks'][$handle]);
            }

            curl_multi_remove_handle($multi, $handle);
            unset($handles[$key]);
            $active--;

            $info = curl_multi_info_read($multi);
        }

        $now = hrtime(true);
        if ($now - $lastPssSample >= 1_000_000_000) {
            $pssPeakKiB = max($pssPeakKiB, asyncBenchPssKiB($rootPids));
            $lastPssSample = $now;
        }
        usleep(500);
    }

    foreach ($handles as $key => $entry) {
        curl_close($entry['handle']);
    }
    curl_multi_close($multi);

    $pssPeakKiB = max($pssPeakKiB, asyncBenchPssKiB($rootPids));

    return ['counts' => $counts, 'issues' => $issues, 'pss_peak_kib' => $pssPeakKiB];
}

/** @return array<string, mixed> */
function soakVerifyPool(string $baseUrl): array
{
    $response = asyncBenchHttp($baseUrl . '/pool', 5);
    if ($response['status'] !== 200) {
        throw new RuntimeException("pool probe failed: HTTP {$response['status']} {$response['body']}");
    }
    $data = json_decode($response['body'], true);
    if (!is_array($data)) {
        throw new RuntimeException('pool probe returned invalid JSON: ' . $response['body']);
    }

    $issues = [];
    if (($data['contextBleed'] ?? null) !== false) {
        $issues[] = 'Context bleed detected: ' . json_encode($data['contextBleed']);
    }
    if (($data['dbClass'] ?? null) !== 'Stride\Async\Db\PooledPdoDatabase') {
        $issues[] = 'expected dbClass Stride\Async\Db\PooledPdoDatabase, got ' . (string) ($data['dbClass'] ?? 'missing');
    }
    if (($data['cacheClass'] ?? null) !== 'Stride\Async\Cache\PooledRedisCache') {
        $issues[] = 'expected cacheClass Stride\Async\Cache\PooledRedisCache, got ' . (string) ($data['cacheClass'] ?? 'missing');
    }
    if (!isset($data['db']) || !is_array($data['db'])) {
        $issues[] = 'db pool stats are missing';
    } else {
        foreach (['active', 'waiters'] as $key) {
            if ((int) ($data['db'][$key] ?? -1) !== 0) {
                $issues[] = "db pool {$key} is not 0: " . json_encode($data['db'][$key] ?? null);
            }
        }
        if ((int) ($data['db']['active'] ?? -1) + (int) ($data['db']['idle'] ?? -1) > (int) ($data['db']['max'] ?? 0)) {
            $issues[] = 'db pool active + idle exceeds its configured maximum';
        }
    }
    if (!isset($data['cache']) || !is_array($data['cache'])) {
        $issues[] = 'cache pool stats are missing';
    } else {
        foreach (['active', 'waiters'] as $key) {
            if ((int) ($data['cache'][$key] ?? -1) !== 0) {
                $issues[] = "cache pool {$key} is not 0: " . json_encode($data['cache'][$key] ?? null);
            }
        }
        if ((int) ($data['cache']['active'] ?? -1) + (int) ($data['cache']['idle'] ?? -1) > (int) ($data['cache']['max'] ?? 0)) {
            $issues[] = 'cache pool active + idle exceeds its configured maximum';
        }
    }
    $coroutineNum = $data['coroutineNum'] ?? null;
    if (!is_int($coroutineNum) || $coroutineNum > 1) {
        $issues[] = 'unexpected coroutine count: ' . json_encode($coroutineNum);
    }

    return ['probe' => $data, 'issues' => $issues];
}

function soakParseArgs(array $argv): array
{
    $options = [
        'concurrency' => 32,
        'total' => 100_000,
        'out' => null,
    ];
    foreach (array_slice($argv, 1) as $arg) {
        if (!str_starts_with($arg, '--')) {
            throw new InvalidArgumentException("unknown argument: {$arg}");
        }
        $parts = explode('=', substr($arg, 2), 2);
        $key = $parts[0];
        $value = $parts[1] ?? 'true';
        if ($key === 'concurrency' || $key === 'total') {
            if (!preg_match('/^\d+$/', $value) || (int) $value < 1) {
                throw new InvalidArgumentException("--{$key} must be a positive integer");
            }
            $options[$key] = (int) $value;
        } elseif ($key === 'out') {
            if ($value === '') {
                throw new InvalidArgumentException('--out must not be empty');
            }
            $options['out'] = $value;
        } else {
            throw new InvalidArgumentException("unknown option: --{$key}");
        }
    }

    return $options;
}

/**
 * @param array{url:string, processes:list<mixed>, signals:list<int>, root_pids:list<int>, run_dir:string} $server
 * @return int
 */
function soakMain(array $argv): int
{
    $options = soakParseArgs($argv);
    $repo = dirname(__DIR__);
    $total = $options['total'];
    $outDir = $options['out'] ?? $repo . '/bench/results/' . date('Y-m-d') . '-soak';
    if (!str_starts_with($outDir, '/')) {
        $outDir = getcwd() . '/' . $outDir;
    }
    if (!is_dir($outDir) && !mkdir($outDir, 0777, true) && !is_dir($outDir)) {
        throw new RuntimeException("cannot create output directory {$outDir}");
    }

    $dsn = getenv('BENCH_DB_DSN');
    if (!is_string($dsn) || $dsn === '') {
        throw new RuntimeException('BENCH_DB_DSN is required for the soak (it needs a real DB for /read, /write, /tx)');
    }
    $user = getenv('BENCH_DB_USER');
    $password = getenv('BENCH_DB_PASSWORD');
    $pdo = new PDO($dsn, is_string($user) && $user !== '' ? $user : null, is_string($password) && $password !== '' ? $password : null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    if (!in_array($driver, ['mysql', 'pgsql'], true)) {
        throw new RuntimeException("the async soak requires MySQL or PostgreSQL, got {$driver}");
    }
    $tableName = 'stride_async_soak_' . bin2hex(random_bytes(6));
    $tableIdentifier = '`' . $tableName . '`';
    $createTable = match ($driver) {
        'mysql' => "CREATE TABLE {$tableIdentifier} (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, payload TEXT NOT NULL) ENGINE=InnoDB",
        'pgsql' => "CREATE TABLE {$tableIdentifier} (id BIGSERIAL PRIMARY KEY, payload TEXT NOT NULL)",
    };
    if ($driver === 'pgsql') {
        $tableIdentifier = '"' . $tableName . '"';
        $createTable = "CREATE TABLE {$tableIdentifier} (id BIGSERIAL PRIMARY KEY, payload TEXT NOT NULL)";
    }
    $pdo->exec($createTable);
    $tableCreated = true;

    try {
        $tmpRoot = sys_get_temp_dir() . '/stride-soak-' . getmypid() . '-' . bin2hex(random_bytes(3));
        if (!mkdir($tmpRoot, 0777, true) && !is_dir($tmpRoot)) {
            throw new RuntimeException("cannot create fixture directory {$tmpRoot}");
        }
        register_shutdown_function(static function () use ($tmpRoot): void {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($tmpRoot, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($iterator as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($tmpRoot);
        });

        $fixtureRoot = $tmpRoot . '/app';
        asyncBenchCreateFixture($repo, $fixtureRoot);
        $controllerPath = $fixtureRoot . '/app/BenchController.php';
        $controllerSource = file_get_contents($controllerPath);
        if (!is_string($controllerSource)) {
            throw new RuntimeException("cannot read generated controller {$controllerPath}");
        }
        asyncBenchWriteFile($controllerPath, str_replace('__SOAK_TABLE__', $tableName, $controllerSource));
        asyncBenchCompileFixture($fixtureRoot);

        $serverOptions = [
            'workers' => 1,
            'poolMax' => 16,
        ];
        $runDir = $tmpRoot . '/run';
        $server = asyncBenchStartServer('swoole', $fixtureRoot, $repo, $serverOptions, $runDir);
        $failures = [];
        $serverStopped = false;
        try {
            asyncBenchWaitReady($server['url'], $server['processes'], $runDir);
            $probe = asyncBenchVerifyRuntime($server['url'], 'swoole');
            $pssReady = asyncBenchPssKiB($server['root_pids']);

            $warmup = soakLoad($server['url'], $options['concurrency'], 1000, $server['root_pids']);
            foreach ($warmup['issues'] as $issue) {
                $failures[] = 'warmup: ' . $issue;
            }
            $pssWarm = asyncBenchPssKiB($server['root_pids']);

            $load = soakLoad($server['url'], $options['concurrency'], $total, $server['root_pids']);
            foreach ($load['issues'] as $issue) {
                $failures[] = $issue;
            }
            foreach ($load['counts'] as $route => $count) {
                if ($count === 0) {
                    $failures[] = "soak route {$route} had no requests";
                }
            }
            foreach ($warmup['counts'] as $route => $count) {
                if ($count === 0) {
                    $failures[] = "warmup route {$route} had no requests";
                }
            }
            $expectedTotal = 0;
            foreach ($load['counts'] as $count) {
                $expectedTotal += $count;
            }
            if ($expectedTotal !== $total) {
                $failures[] = "soak made {$expectedTotal} requests, expected {$total}";
            }
            if ((int) $load['counts']['error'] === 0) {
                $failures[] = 'soak route error had no requests (HTTP 500 coverage missing)';
            }
            if ((int) $load['counts']['timeout'] === 0) {
                $failures[] = 'soak route timeout had no requests (client cut coverage missing)';
            }
            if ((int) $load['counts']['sse'] === 0) {
                $failures[] = 'soak route sse had no requests (cancelled stream coverage missing)';
            }

            usleep(SOAK_DRAIN_GRACE_MS * 1000);
            $pool = soakVerifyPool($server['url']);
            foreach ($pool['issues'] as $issue) {
                $failures[] = $issue;
            }

            $pssAfter = asyncBenchPssKiB($server['root_pids']);
            $pssPeak = max($load['pss_peak_kib'], $pssAfter);
            $pssGrowthLimitKiB = SOAK_PSS_GROWTH_LIMIT_KIB;
            if ($pssPeak > $pssWarm + $pssGrowthLimitKiB) {
                $failures[] = "steady-state PSS peak grew beyond {$pssGrowthLimitKiB} KiB: warm {$pssWarm} KiB, peak {$pssPeak} KiB";
            }

            $exits = asyncBenchStopServer($server);
            $serverStopped = true;
            foreach ($exits as $index => $exit) {
                if ($exit !== 0) {
                    $failures[] = "server process {$index} exited with {$exit}";
                }
            }

            $pdo->exec("DROP TABLE IF EXISTS {$tableIdentifier}");
            $tableCreated = false;

            $data = [
                'date' => date('Y-m-d'),
                'options' => $options,
                'environment' => [
                    'php_version' => PHP_VERSION,
                    'php_zts' => (bool) PHP_ZTS,
                    'swoole_version' => extension_loaded('swoole') ? (string) phpversion('swoole') : null,
                ],
                'total' => $total,
                'counts' => $load['counts'],
                'pool_probe' => $pool['probe'],
                'pss_ready_kib' => $pssReady,
                'pss_warm_kib' => $pssWarm,
                'pss_peak_kib' => $pssPeak,
                'pss_after_kib' => $pssAfter,
                'pss_growth_limit_kib' => $pssGrowthLimitKiB,
                'failures' => $failures,
            ];
            $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            file_put_contents($outDir . '/summary.json', $json);

            $lines = [
                '# Stride mixed soak — ' . $data['date'],
                '',
                "PHP {$data['environment']['php_version']}, {$driver}, total {$total} requests, concurrency {$options['concurrency']}.",
                '',
                '| Route | Requests |',
                '|---|---:|',
            ];
            foreach ($load['counts'] as $route => $count) {
                $lines[] = "| {$route} | {$count} |";
            }
            $lines[] = '';
            $lines[] = sprintf(
                'PSS ready %d KiB, warmed %d KiB, peak %d KiB, after %d KiB; peak growth limit after warmup: %d KiB.',
                $pssReady,
                $pssWarm,
                $pssPeak,
                $pssAfter,
                $pssGrowthLimitKiB,
            );
            $lines[] = '';
            if ($failures === []) {
                $lines[] = 'PASS: no failures.';
            } else {
                $lines[] = 'FAIL:';
                foreach ($failures as $failure) {
                    $lines[] = '- ' . $failure;
                }
            }
            file_put_contents($outDir . '/report.md', implode("\n", $lines) . "\n");

            foreach ($failures as $failure) {
                fwrite(STDERR, "failure: {$failure}\n");
            }
        } finally {
            if (!$serverStopped) {
                $exits = asyncBenchStopServer($server);
                foreach ($exits as $index => $exit) {
                    if ($exit !== 0) {
                        $failures[] = "server process {$index} exited with {$exit}";
                    }
                }
            }
        }

        return $failures === [] ? 0 : 1;
    } finally {
        if ($tableCreated) {
            $pdo->exec("DROP TABLE IF EXISTS {$tableIdentifier}");
        }
    }
}

if (!defined('SOAK_LIB')) {
    try {
        exit(soakMain($argv ?? []));
    } catch (Throwable $error) {
        fwrite(STDERR, 'error: ' . $error->getMessage() . "\n");
        exit(1);
    }
}
