<?php

declare(strict_types=1);

// Real-HTTP benchmark harness (M5).
//
//   php bench/real.php [--apps=stride,plain,slim,symfony,laravel] [--scenarios=S0,S1,...]
//                      [--runs=5] [--duration=2s] [--warmup=2s]
//                      [--connections=50] [--threads=4] [--runtime=fpm|builtin]
//                      [--fpm-workers=8] [--out=bench/results/<date>-real]
//
// Builds/seeds each fixture app under bench/apps/, serves it through
// nginx + php-fpm (default, production-like), verifies every scenario
// endpoint over HTTP, then measures with wrk (warmup + N runs). Raw wrk
// output lands in <out>/raw/, the machine-readable summary in
// <out>/summary.json, and a rendered report next to it. The existing
// in-process microbenchmarks (bench/run.php) are untouched.
//
// Scenarios (matching endpoint outcomes; S3 fixture internals differ):
//   S0  GET  /health          -> {"ok":true}
//   S1  GET  /users/42        -> {"id":42,"label":"user-42"}
//   S2  POST /users (valid)   -> 201 {"id":1001,...}
//   S2i POST /users (invalid) -> 422
//   S3  GET  /middleware      -> four response markers
//   S4  GET  /db/user/42      -> one prepared SELECT (SQLite)
//   S5  GET  /db/users?n=10   -> 10 prepared SELECTs (SQLite)
//   S6  POST /db/users        -> INSERT in a transaction (SQLite)

const BENCH_APPS = ['stride', 'plain', 'slim', 'symfony', 'laravel'];
const BENCH_SCENARIOS = ['S0', 'S1', 'S2', 'S2i', 'S3', 'S4', 'S5', 'S6'];
const BENCH_VALID_BODY = '{"name":"Ada","email":"ada@example.com","age":30}';
const BENCH_INVALID_BODY = '{"name":"A","email":"not-an-email","age":17}';

/** @return array<string, mixed> */
function benchParseArgs(array $argv): array
{
    $options = [
        'apps' => BENCH_APPS,
        'scenarios' => BENCH_SCENARIOS,
        'runs' => 5,
        'duration' => '2s',
        'warmup' => '2s',
        'connections' => 50,
        'threads' => 4,
        'runtime' => 'fpm',
        'fpmWorkers' => 8,
        'sweeps' => 1,
        'out' => null,
        'skipInstall' => false,
        'onlyVerify' => false,
    ];

    foreach (array_slice($argv, 1) as $arg) {
        if ($arg === '--help' || $arg === '-h') {
            echo "usage: php bench/real.php [--apps=stride,plain,slim,symfony,laravel] [--scenarios=S0,S1,S2,S2i,S3,S4,S5,S6]\n";
            echo "  [--runs=5] [--duration=2s] [--warmup=2s] [--connections=50] [--threads=4]\n";
            echo "  [--runtime=fpm|builtin] [--fpm-workers=8] [--sweeps=1] [--out=<dir>] [--skip-install] [--only-verify]\n";
            exit(0);
        }
        if (!str_starts_with($arg, '--')) {
            throw new InvalidArgumentException("unknown argument: {$arg}");
        }
        $keyValues = explode('=', substr($arg, 2), 2);
        $key = $keyValues[0];
        $value = $keyValues[1] ?? 'true';
        switch ($key) {
            case 'apps':
                $options['apps'] = array_values(array_filter(array_map('trim', explode(',', $value))));
                break;
            case 'scenarios':
                $options['scenarios'] = array_values(array_filter(array_map('trim', explode(',', $value))));
                break;
            case 'runs':
            case 'connections':
            case 'threads':
            case 'fpm-workers':
            case 'sweeps':
                $int = (int) $value;
                if ($int < 1) {
                    throw new InvalidArgumentException("--{$key} must be >= 1");
                }
                if ($key === 'sweeps' && $int > 10) {
                    throw new InvalidArgumentException('--sweeps must be <= 10');
                }
                $options[lcfirst(str_replace(' ', '', ucwords(str_replace('-', ' ', $key))))] = $int;
                break;
            case 'duration':
            case 'warmup':
                if (preg_match('/^\d+[sm]$/', $value) !== 1) {
                    throw new InvalidArgumentException("--{$key} must look like 2s or 1m, got: {$value}");
                }
                $options[$key] = $value;
                break;
            case 'runtime':
                if (!in_array($value, ['fpm', 'builtin'], true)) {
                    throw new InvalidArgumentException('--runtime must be fpm or builtin');
                }
                $options['runtime'] = $value;
                break;
            case 'out':
                $options['out'] = $value;
                break;
            case 'skip-install':
                $options['skipInstall'] = true;
                break;
            case 'only-verify':
                $options['onlyVerify'] = true;
                break;
            default:
                throw new InvalidArgumentException("unknown option: --{$key}");
        }
    }

    foreach ($options['apps'] as $app) {
        if (!in_array($app, BENCH_APPS, true)) {
            throw new InvalidArgumentException("unknown app: {$app} (known: " . implode(',', BENCH_APPS) . ')');
        }
    }
    foreach ($options['scenarios'] as $scenario) {
        if (!in_array($scenario, BENCH_SCENARIOS, true)) {
            throw new InvalidArgumentException("unknown scenario: {$scenario} (known: " . implode(',', BENCH_SCENARIOS) . ')');
        }
    }
    if ($options['apps'] === []) {
        throw new InvalidArgumentException('--apps must include at least one app');
    }
    if ($options['scenarios'] === []) {
        throw new InvalidArgumentException('--scenarios must include at least one scenario');
    }
    if ($options['out'] === '') {
        throw new InvalidArgumentException('--out must not be empty');
    }
    if (count(array_unique($options['apps'])) !== count($options['apps'])) {
        throw new InvalidArgumentException('--apps must not repeat an app');
    }
    if (count(array_unique($options['scenarios'])) !== count($options['scenarios'])) {
        throw new InvalidArgumentException('--scenarios must not repeat a scenario');
    }

    return $options;
}

/** @return array{code:int, stdout:string, stderr:string} */
function benchRunCommand(array $command, ?array $env = null, ?string $cwd = null): array
{
    $stdoutFile = tmpfile();
    $stderrFile = tmpfile();
    if ($stdoutFile === false || $stderrFile === false) {
        if (is_resource($stdoutFile)) {
            fclose($stdoutFile);
        }
        if (is_resource($stderrFile)) {
            fclose($stderrFile);
        }
        throw new RuntimeException('cannot create temporary output files for command');
    }
    $descriptors = [0 => ['pipe', 'r'], 1 => $stdoutFile, 2 => $stderrFile];
    $process = proc_open($command, $descriptors, $pipes, $cwd, $env);
    if (!is_resource($process)) {
        fclose($stdoutFile);
        fclose($stderrFile);
        throw new RuntimeException('cannot start command: ' . implode(' ', $command));
    }
    fclose($pipes[0]);
    $code = proc_close($process);
    rewind($stdoutFile);
    rewind($stderrFile);
    $stdout = (string) stream_get_contents($stdoutFile);
    $stderr = (string) stream_get_contents($stderrFile);
    fclose($stdoutFile);
    fclose($stderrFile);

    return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
}

function benchEnv(array $extra = []): array
{
    $env = getenv();
    if (!is_array($env)) {
        $env = [];
    }

    return array_merge($env, $extra);
}

function benchFreePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($socket === false) {
        throw new RuntimeException("cannot allocate a port: {$error}");
    }
    $name = (string) stream_socket_get_name($socket, false);
    fclose($socket);

    return (int) substr($name, strrpos($name, ':') + 1);
}

/** @return array{status:int, headers:array<string, string>, body:string} */
function benchHttp(string $method, string $url, ?string $body = null, array $headers = [], int $timeout = 10): array
{
    $headerLines = [];
    foreach ($headers as $name => $value) {
        $headerLines[] = $name . ': ' . $value;
    }
    $context = stream_context_create(['http' => [
        'method' => $method,
        'header' => implode("\r\n", $headerLines),
        'content' => $body ?? '',
        'ignore_errors' => true,
        'timeout' => $timeout,
        'follow_location' => 0,
    ]]);
    $result = @file_get_contents($url, false, $context);
    $status = 0;
    $parsed = [];
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\d+\.\d+ (\d+)#', $line, $m) === 1) {
            $status = (int) $m[1];
            continue;
        }
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $parsed[strtolower(trim($name))] = trim($value);
        }
    }

    return ['status' => $status, 'headers' => $parsed, 'body' => is_string($result) ? $result : ''];
}

function benchSeedDb(string $path, string $repo): void
{
    $result = benchRunCommand([PHP_BINARY, $repo . '/bench/seed-db.php', $path]);
    if ($result['code'] !== 0) {
        throw new RuntimeException('seeding failed for ' . $path . ': ' . $result['stderr'] . $result['stdout']);
    }
}

/** @return list<int> */
function benchProcessTree(int $rootPid): array
{
    $pids = [$rootPid];
    $byParent = [];
    foreach (glob('/proc/[0-9]*/stat') ?: [] as $statFile) {
        $stat = @file_get_contents($statFile);
        if (!is_string($stat)) {
            continue;
        }
        $close = strrpos($stat, ')');
        if ($close === false) {
            continue;
        }
        $fields = preg_split('/\s+/', trim(substr($stat, $close + 2))) ?: [];
        // fields after comm: state ppid ...
        if (isset($fields[1]) && is_numeric($fields[1])) {
            $pid = (int) basename(dirname($statFile));
            $byParent[(int) $fields[1]][] = $pid;
        }
    }
    $queue = [$rootPid];
    while ($queue !== []) {
        $parent = array_shift($queue);
        foreach ($byParent[$parent] ?? [] as $child) {
            $pids[] = $child;
            $queue[] = $child;
        }
    }

    return $pids;
}

/** @param list<int> $pids */
function benchRssKiB(array $pids): int
{
    $total = 0;
    foreach ($pids as $pid) {
        $status = @file_get_contents("/proc/{$pid}/status");
        if (is_string($status) && preg_match('/^VmRSS:\s+(\d+) kB/m', $status, $m) === 1) {
            $total += (int) $m[1];
        }
    }

    return $total;
}

/** @param list<int> $pids */
function benchCpuSeconds(array $pids): float
{
    $ticks = 0;
    foreach ($pids as $pid) {
        $stat = @file_get_contents("/proc/{$pid}/stat");
        if (!is_string($stat)) {
            continue;
        }
        $close = strrpos($stat, ')');
        if ($close === false) {
            continue;
        }
        $fields = preg_split('/\s+/', trim(substr($stat, $close + 2))) ?: [];
        // after comm: [0]=state [1]=ppid ... [11]=utime [12]=stime (pid+comm removed)
        $ticks += (int) ($fields[11] ?? 0) + (int) ($fields[12] ?? 0);
    }

    return $ticks / 100.0;
}

function benchVerify(array $scenarios, string $baseUrl): void
{
    $json = static function (string $method, string $path, ?string $body = null) use ($baseUrl): array {
        $headers = $body !== null ? ['Content-Type' => 'application/json'] : [];
        $response = benchHttp($method, $baseUrl . $path, $body, $headers);
        $decoded = json_decode($response['body'], true);

        return [$response, $decoded];
    };
    $fail = static function (string $message): never {
        throw new RuntimeException('endpoint verification failed: ' . $message);
    };

    foreach ($scenarios as $scenario) {
        switch ($scenario) {
            case 'S0':
                [$r, $d] = $json('GET', '/health');
                if ($r['status'] !== 200 || $d !== ['ok' => true]) {
                    $fail("S0 GET /health -> {$r['status']} {$r['body']}");
                }
                break;
            case 'S1':
                [$r, $d] = $json('GET', '/users/42');
                if ($r['status'] !== 200 || $d !== ['id' => 42, 'label' => 'user-42']) {
                    $fail("S1 GET /users/42 -> {$r['status']} {$r['body']}");
                }
                break;
            case 'S2':
                [$r, $d] = $json('POST', '/users', BENCH_VALID_BODY);
                if ($r['status'] !== 201 || $d !== ['id' => 1001, 'name' => 'Ada', 'email' => 'ada@example.com', 'age' => 30]) {
                    $fail("S2 POST /users -> {$r['status']} {$r['body']}");
                }
                break;
            case 'S2i':
                [$r] = $json('POST', '/users', BENCH_INVALID_BODY);
                if ($r['status'] !== 422) {
                    $fail("S2i POST /users (invalid) -> {$r['status']} {$r['body']}");
                }
                break;
            case 'S3':
                [$r, $d] = $json('GET', '/middleware');
                $headersOk = ($r['headers']['x-bench-mw-1'] ?? null) === '1'
                    && ($r['headers']['x-bench-mw-2'] ?? null) === '1'
                    && ($r['headers']['x-bench-mw-3'] ?? null) === '1'
                    && ($r['headers']['x-bench-mw-4'] ?? null) === '1';
                if ($r['status'] !== 200 || $d !== ['ok' => true, 'middleware' => 4] || !$headersOk) {
                    $fail("S3 GET /middleware -> {$r['status']} {$r['body']} headers=" . json_encode($r['headers']));
                }
                break;
            case 'S4':
                [$r, $d] = $json('GET', '/db/user/42');
                if ($r['status'] !== 200 || $d !== ['id' => 42, 'name' => 'user42', 'email' => 'user42@example.com', 'age' => 62]) {
                    $fail("S4 GET /db/user/42 -> {$r['status']} {$r['body']}");
                }
                break;
            case 'S5':
                [$r, $d] = $json('GET', '/db/users?n=10');
                if ($r['status'] !== 200 || !is_array($d) || count($d) !== 10 || ($d[0]['id'] ?? null) !== 1 || ($d[9]['id'] ?? null) !== 10) {
                    $fail("S5 GET /db/users?n=10 -> {$r['status']} {$r['body']}");
                }
                break;
            case 'S6':
                [$r, $d] = $json('POST', '/db/users', BENCH_VALID_BODY);
                if ($r['status'] !== 201 || !is_array($d) || ($d['name'] ?? null) !== 'Ada' || ($d['email'] ?? null) !== 'ada@example.com' || ($d['age'] ?? null) !== 30 || !is_int($d['id'] ?? null)) {
                    $fail("S6 POST /db/users -> {$r['status']} {$r['body']}");
                }
                break;
        }
    }
}

/** @return array{url:string, processes:list<mixed>, runDir:?string} */
function benchStartApp(string $app, string $appRoot, string $runtime, int $fpmWorkers, string $repo): array
{
    $docroot = $appRoot . '/public';
    $dbPath = $appRoot . '/var/bench.sqlite';
    $runDir = sys_get_temp_dir() . '/stride-real-' . getmypid() . '-' . $app . '-' . bin2hex(random_bytes(3));
    if (!mkdir($runDir, 0777, true) && !is_dir($runDir)) {
        throw new RuntimeException("cannot create run directory {$runDir}");
    }

    if ($runtime === 'builtin') {
        $port = benchFreePort();
        $stdout = fopen($runDir . '/server.out', 'w');
        $stderr = fopen($runDir . '/server.err', 'w');
        $command = [
            PHP_BINARY,
            '-d', 'opcache.enable=1',
            '-d', 'opcache.enable_cli=1',
            '-d', 'opcache.jit=off',
            '-S', '127.0.0.1:' . $port,
            '-t', $docroot,
        ];
        $env = benchEnv([
            'BENCH_DB' => $dbPath,
            'APP_ENV' => 'prod',
            'APP_DEBUG' => '0',
            'STRIDE_AUTOLOAD' => $repo . '/src/autoload.php',
        ]);
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => $stdout, 2 => $stderr], $pipes, $docroot, $env);
        if (!is_resource($process)) {
            throw new RuntimeException("cannot start php -S for {$app}");
        }
        fclose($pipes[0]);
        fclose($stdout);
        fclose($stderr);

        return ['url' => 'http://127.0.0.1:' . $port, 'processes' => [$process], 'runDir' => $runDir];
    }

    // nginx + php-fpm
    $httpPort = benchFreePort();
    $fpmPort = benchFreePort();
    while ($fpmPort === $httpPort) {
        $fpmPort = benchFreePort();
    }
    $user = (string) (getenv('USER') ?: 'www-data');
    $group = $user;
    if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
        $info = posix_getpwuid(posix_geteuid());
        if (is_array($info)) {
            $user = (string) ($info['name'] ?? $user);
            if (function_exists('posix_getgrgid') && isset($info['gid'])) {
                $gr = posix_getgrgid((int) $info['gid']);
                if (is_array($gr) && isset($gr['name'])) {
                    $group = (string) $gr['name'];
                }
            }
        }
    }
    $fpmBin = '';
    foreach (['php-fpm' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION, 'php-fpm'] as $candidate) {
        $found = trim((string) shell_exec('command -v ' . escapeshellarg($candidate) . ' 2>/dev/null'));
        if ($found !== '' && is_executable($found)) {
            $fpmBin = $found;
            break;
        }
    }
    $nginxBin = trim((string) shell_exec('command -v nginx 2>/dev/null'));
    if ($fpmBin === '' || !is_executable($fpmBin)) {
        throw new RuntimeException('php-fpm binary not found (install php-fpm8.4 or use --runtime=builtin)');
    }
    if ($nginxBin === '' || !is_executable($nginxBin)) {
        throw new RuntimeException('nginx binary not found (install nginx or use --runtime=builtin)');
    }

    $fpmConf = <<<CONF
        [global]
        pid = {$runDir}/php-fpm.pid
        error_log = {$runDir}/php-fpm-error.log
        daemonize = no

        [www]
        user = {$user}
        group = {$group}
        listen = 127.0.0.1:{$fpmPort}
        listen.owner = {$user}
        listen.group = {$group}
        clear_env = no
        pm = static
        pm.max_children = {$fpmWorkers}
        pm.max_requests = 0
        php_admin_value[error_log] = {$runDir}/fpm-error.log
        php_admin_flag[log_errors] = on
        php_admin_value[display_errors] = Off
        php_admin_value[opcache.enable] = 1
        php_admin_value[opcache.memory_consumption] = 128
        php_admin_value[opcache.max_accelerated_files] = 20000
        php_admin_value[opcache.validate_timestamps] = 0
        php_admin_value[opcache.jit] = off
        env[BENCH_DB] = {$dbPath}
        env[APP_ENV] = prod
        env[APP_DEBUG] = 0
        env[STRIDE_AUTOLOAD] = {$repo}/src/autoload.php
        CONF;
    file_put_contents($runDir . '/php-fpm.conf', $fpmConf);

    $fastcgiParams = <<<'PARAMS'
        fastcgi_param QUERY_STRING $query_string;
        fastcgi_param REQUEST_METHOD $request_method;
        fastcgi_param CONTENT_TYPE $content_type;
        fastcgi_param CONTENT_LENGTH $content_length;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_param SCRIPT_NAME $fastcgi_script_name;
        fastcgi_param PATH_INFO $fastcgi_path_info;
        fastcgi_param REQUEST_URI $request_uri;
        fastcgi_param DOCUMENT_URI $document_uri;
        fastcgi_param DOCUMENT_ROOT $document_root;
        fastcgi_param SERVER_PROTOCOL $server_protocol;
        fastcgi_param REQUEST_SCHEME $scheme;
        fastcgi_param HTTPS $https if_not_empty;
        fastcgi_param GATEWAY_INTERFACE CGI/1.1;
        fastcgi_param SERVER_SOFTWARE nginx;
        fastcgi_param REMOTE_ADDR $remote_addr;
        fastcgi_param REMOTE_PORT $remote_port;
        fastcgi_param SERVER_ADDR $server_addr;
        fastcgi_param SERVER_PORT $server_port;
        fastcgi_param SERVER_NAME $server_name;
        fastcgi_param REDIRECT_STATUS 200;
        PARAMS;
    file_put_contents($runDir . '/fastcgi_params', $fastcgiParams);

    $mimeInclude = is_file('/etc/nginx/mime.types') ? "include /etc/nginx/mime.types;\n" : '';
    $nginxConf = <<<CONF
        pid {$runDir}/nginx.pid;
        error_log {$runDir}/nginx-error.log warn;
        events { worker_connections 1024; }
        http {
            {$mimeInclude}access_log off;
            client_body_temp_path {$runDir}/client_body;
            proxy_temp_path {$runDir}/proxy;
            fastcgi_temp_path {$runDir}/fastcgi;
            uwsgi_temp_path {$runDir}/uwsgi;
            scgi_temp_path {$runDir}/scgi;
            server {
                listen 127.0.0.1:{$httpPort};
                root {$docroot};
                index index.php;
                location / { try_files \$uri /index.php\$is_args\$args; }
                location ~ \\.php\$ {
                    fastcgi_pass 127.0.0.1:{$fpmPort};
                    fastcgi_index index.php;
                    include {$runDir}/fastcgi_params;
                }
            }
        }
        CONF;
    file_put_contents($runDir . '/nginx.conf', $nginxConf);

    $test = benchRunCommand([$nginxBin, '-t', '-c', $runDir . '/nginx.conf', '-p', $runDir]);
    if ($test['code'] !== 0) {
        throw new RuntimeException("nginx config invalid for {$app}: " . $test['stderr'] . $test['stdout']);
    }

    $env = benchEnv(['BENCH_DB' => $dbPath, 'APP_ENV' => 'prod', 'APP_DEBUG' => '0']);
    $fpmOut = fopen($runDir . '/php-fpm.out', 'w');
    $fpmErr = fopen($runDir . '/php-fpm.err', 'w');
    $fpm = proc_open([$fpmBin, '-y', $runDir . '/php-fpm.conf', '-F'], [0 => ['pipe', 'r'], 1 => $fpmOut, 2 => $fpmErr], $fpmPipes, $runDir, $env);
    if (!is_resource($fpm)) {
        throw new RuntimeException("cannot start php-fpm for {$app}");
    }
    fclose($fpmPipes[0]);
    fclose($fpmOut);
    fclose($fpmErr);

    $nginxOut = fopen($runDir . '/nginx.out', 'w');
    $nginxErr = fopen($runDir . '/nginx.err', 'w');
    $nginx = proc_open([$nginxBin, '-c', $runDir . '/nginx.conf', '-p', $runDir, '-g', 'daemon off;'], [0 => ['pipe', 'r'], 1 => $nginxOut, 2 => $nginxErr], $nginxPipes, $runDir, $env);
    if (!is_resource($nginx)) {
        benchStopProcess($fpm);
        throw new RuntimeException("cannot start nginx for {$app}");
    }
    fclose($nginxPipes[0]);
    fclose($nginxOut);
    fclose($nginxErr);

    return ['url' => 'http://127.0.0.1:' . $httpPort, 'processes' => [$nginx, $fpm], 'runDir' => $runDir];
}

function benchStopProcess(mixed $process, int $signal = 15): void
{
    if (!is_resource($process)) {
        return;
    }
    proc_terminate($process, $signal);
    for ($i = 0; $i < 50; $i++) {
        $status = proc_get_status($process);
        if (!$status['running']) {
            break;
        }
        usleep(100_000);
    }
    $status = proc_get_status($process);
    if ($status['running']) {
        proc_terminate($process, 9);
    }
    proc_close($process);
}

/** @param list<mixed> $processes */
function benchWaitReady(string $baseUrl, array $processes): void
{
    for ($attempt = 0; $attempt < 100; $attempt++) {
        foreach ($processes as $process) {
            if (is_resource($process)) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    throw new RuntimeException("server process exited early with code {$status['exitcode']}");
                }
            }
        }
        try {
            $response = benchHttp('GET', $baseUrl . '/health', null, [], 2);
            if ($response['status'] === 200) {
                return;
            }
        } catch (Throwable) {
            // not up yet
        }
        usleep(100_000);
    }

    throw new RuntimeException("server did not become ready at {$baseUrl}/health");
}

/** @param list<mixed> $processes @return list<int> */
function benchServerPids(array $processes): array
{
    $pids = [];
    foreach ($processes as $process) {
        if (is_resource($process)) {
            $pids[] = (int) proc_get_status($process)['pid'];
        }
    }

    return $pids;
}

function benchDurationToMs(string $value): float
{
    if (preg_match('/^([\d.]+)\s*(us|ms|s)$/', trim($value), $m) !== 1) {
        return 0.0;
    }
    $number = (float) $m[1];

    return match ($m[2]) {
        'us' => $number / 1000,
        'ms' => $number,
        default => $number * 1000,
    };
}

function benchSiToFloat(string $value): float
{
    $value = trim($value);
    $multiplier = 1.0;
    if (str_ends_with($value, 'k')) {
        $multiplier = 1_000.0;
        $value = substr($value, 0, -1);
    } elseif (str_ends_with($value, 'M')) {
        $multiplier = 1_000_000.0;
        $value = substr($value, 0, -1);
    } elseif (str_ends_with($value, 'G')) {
        $multiplier = 1_000_000_000.0;
        $value = substr($value, 0, -1);
    }

    return (float) $value * $multiplier;
}

/** @return array<string, mixed> */
function benchParseWrk(string $output): array
{
    $parsed = [
        'requests' => 0,
        'requests_per_sec' => 0.0,
        'latency_avg_ms' => 0.0,
        'latency_p50_ms' => 0.0,
        'latency_p75_ms' => 0.0,
        'latency_p90_ms' => 0.0,
        'latency_p99_ms' => 0.0,
        'latency_max_ms' => 0.0,
        'socket_errors' => 0,
        'non_2xx' => 0,
    ];
    foreach (explode("\n", $output) as $line) {
        if (preg_match('/^\s*(\d+) requests in /', $line, $m) === 1) {
            $parsed['requests'] = (int) $m[1];
        } elseif (preg_match('/^Requests\/sec:\s+([\d.]+)/', $line, $m) === 1) {
            $parsed['requests_per_sec'] = (float) $m[1];
        } elseif (preg_match('/^\s*Latency\s+(\S+)\s+(\S+)\s+(\S+)/', $line, $m) === 1) {
            $parsed['latency_avg_ms'] = benchDurationToMs($m[1]);
            $parsed['latency_max_ms'] = benchDurationToMs($m[3]);
        } elseif (preg_match('/^\s*Req\/Sec\s+(\S+)\s+(\S+)/', $line, $m) === 1) {
            $parsed['requests_per_sec'] = benchSiToFloat($m[1]);
        } elseif (preg_match('/^\s+(50|75|90|99)%\s+(\S+)/', $line, $m) === 1) {
            $parsed['latency_p' . $m[1] . '_ms'] = benchDurationToMs($m[2]);
        } elseif (preg_match('/Socket errors: connect (\d+), read (\d+), write (\d+), timeout (\d+)/', $line, $m) === 1) {
            $parsed['socket_errors'] = (int) $m[1] + (int) $m[2] + (int) $m[3] + (int) $m[4];
        } elseif (preg_match('/Non-2xx or 3xx responses:\s+(\d+)/', $line, $m) === 1) {
            $parsed['non_2xx'] = (int) $m[1];
        }
    }

    return $parsed;
}

/** @return array<string, mixed> parsed wrk run plus raw output */
function benchRunWrk(string $wrkBin, string $url, array $options, ?string $script, string $duration): array
{
    $command = [
        $wrkBin,
        '-t', (string) $options['threads'],
        '-c', (string) $options['connections'],
        '-d', $duration,
        '--timeout', '10s',
        '--latency',
    ];
    if ($script !== null) {
        $command[] = '-s';
        $command[] = $script;
    }
    $command[] = $url;
    $result = benchRunCommand($command);
    $raw = implode(' ', $command) . "\n" . $result['stdout'] . $result['stderr'];
    if ($result['code'] !== 0) {
        $raw .= "\n[wrk exited with code {$result['code']}]\n";
    }
    $parsed = benchParseWrk($result['stdout'] . $result['stderr']);
    $parsed['raw'] = $raw;

    return $parsed;
}

/**
 * @param list<array<string, mixed>> $runs
 * @return array<string, mixed>
 */
function benchAggregate(array $runs): array
{
    $rates = array_map(static fn (array $r): float => (float) $r['requests_per_sec'], $runs);
    $sorted = $rates;
    sort($sorted);
    $count = count($sorted);
    $median = 0.0;
    if ($count % 2 === 1) {
        $median = $sorted[intdiv($count, 2)];
    } elseif ($count >= 2) {
        $median = ($sorted[intdiv($count, 2) - 1] + $sorted[intdiv($count, 2)]) / 2;
    }
    $mean = $count === 0 ? 0.0 : array_sum($rates) / $count;
    $variance = 0.0;
    foreach ($rates as $rate) {
        $variance += ($rate - $mean) ** 2;
    }
    $stdev = $count === 0 ? 0.0 : sqrt($variance / $count);
    $medianOf = static function (string $key) use ($runs): float {
        $values = array_map(static fn (array $r): float => (float) ($r[$key] ?? 0), $runs);
        sort($values);
        $n = count($values);
        if ($n === 0) {
            return 0.0;
        }
        return $n % 2 === 1 ? $values[intdiv($n, 2)] : ($values[intdiv($n, 2) - 1] + $values[intdiv($n, 2)]) / 2;
    };

    return [
        'runs' => $count,
        'median_req_per_sec' => $median,
        'min_req_per_sec' => $count === 0 ? 0.0 : $sorted[0],
        'max_req_per_sec' => $count === 0 ? 0.0 : $sorted[$count - 1],
        'mean_req_per_sec' => $mean,
        'cv_percent' => $mean > 0 ? ($stdev / $mean) * 100 : 0.0,
        'median_p50_ms' => $medianOf('latency_p50_ms'),
        'median_p90_ms' => $medianOf('latency_p90_ms'),
        'median_p99_ms' => $medianOf('latency_p99_ms'),
        'socket_errors' => array_sum(array_map(static fn (array $r): int => (int) $r['socket_errors'], $runs)),
        'non_2xx' => array_sum(array_map(static fn (array $r): int => (int) $r['non_2xx'], $runs)),
    ];
}

/** @return array<string, mixed> */
function benchScenarioDef(string $scenario): array
{
    return match ($scenario) {
        'S0' => ['method' => 'GET', 'path' => '/health'],
        'S1' => ['method' => 'GET', 'path' => '/users/42'],
        'S2' => ['method' => 'POST', 'path' => '/users', 'body' => BENCH_VALID_BODY],
        'S2i' => ['method' => 'POST', 'path' => '/users', 'body' => BENCH_INVALID_BODY, 'expect_non_2xx' => true],
        'S3' => ['method' => 'GET', 'path' => '/middleware'],
        'S4' => ['method' => 'GET', 'path' => '/db/user/42'],
        'S5' => ['method' => 'GET', 'path' => '/db/users?n=10'],
        'S6' => ['method' => 'POST', 'path' => '/db/users', 'body' => BENCH_VALID_BODY],
        default => throw new InvalidArgumentException("unknown scenario {$scenario}"),
    };
}

/** @param list<string> $wanted */
function benchLockVersions(string $appRoot, array $wanted): array
{
    $lockFile = $appRoot . '/composer.lock';
    if (!is_file($lockFile)) {
        return [];
    }
    $lock = json_decode((string) file_get_contents($lockFile), true);
    $versions = [];
    foreach (['packages', 'packages-dev'] as $section) {
        foreach (($lock[$section] ?? []) as $package) {
            if (isset($package['name'], $package['version']) && in_array($package['name'], $wanted, true)) {
                $versions[$package['name']] = (string) $package['version'];
            }
        }
    }

    return $versions;
}

/** @return array<string, mixed> */
function benchEnvironment(string $repo, array $apps): array
{
    $commit = trim((string) shell_exec('git -C ' . escapeshellarg($repo) . ' rev-parse HEAD 2>/dev/null'));
    $status = trim((string) shell_exec('git -C ' . escapeshellarg($repo) . ' status --porcelain --untracked-files=all 2>/dev/null'));
    $dirty = $status !== '';
    $cpu = php_uname('m');
    $cpuinfo = @file_get_contents('/proc/cpuinfo');
    if (is_string($cpuinfo) && preg_match('/^model name\s*:\s*(.+)$/m', $cpuinfo, $m) === 1) {
        $cpu = trim($m[1]);
    }
    $governor = trim((string) @file_get_contents('/sys/devices/system/cpu/cpu0/cpufreq/scaling_governor'));
    $noTurbo = trim((string) @file_get_contents('/sys/devices/system/cpu/intel_pstate/no_turbo'));
    $cores = trim((string) shell_exec('nproc 2>/dev/null'));
    $wrkVersion = trim((string) shell_exec('wrk --version 2>&1 | head -1'));
    $nginxVersion = trim((string) shell_exec('nginx -v 2>&1'));
    $fpmVersion = trim((string) shell_exec('php-fpm8.4 -v 2>/dev/null | head -1'));
    if ($fpmVersion === '') {
        $fpmVersion = trim((string) shell_exec('php-fpm -v 2>/dev/null | head -1'));
    }
    $versions = [];
    foreach ($apps as $app) {
        $root = $repo . '/bench/apps/' . $app;
        $versions[$app] = match ($app) {
            'stride' => ['stride/framework' => 'repo (' . substr($commit, 0, 7) . ')', 'stride/db' => 'repo packages/db'],
            'plain' => ['none' => 'plain PHP (no framework)'],
            'slim' => benchLockVersions($root, ['slim/slim', 'slim/psr7', 'nikic/fast-route']),
            'symfony' => benchLockVersions($root, ['symfony/framework-bundle', 'symfony/http-kernel', 'symfony/routing']),
            'laravel' => benchLockVersions($root, ['laravel/framework']),
            default => [],
        };
    }

    return [
        'date' => date('c'),
        'commit' => $commit === '' ? 'unknown' : $commit . ($dirty ? '+dirty' : ''),
        'source_status' => $status === '' ? [] : explode("\n", $status),
        'uname' => php_uname(),
        'cpu' => $cpu,
        'cores' => $cores === '' ? 'unknown' : $cores,
        'governor' => $governor === '' ? 'unavailable' : $governor,
        'turbo_disabled' => $noTurbo === '' ? 'unavailable' : ($noTurbo === '1' ? 'yes' : 'no'),
        'php_version' => PHP_VERSION,
        'php_sapi_cli' => PHP_SAPI,
        'extensions' => [
            'opcache' => extension_loaded('Zend OPcache') ? (string) phpversion('Zend OPcache') : 'missing',
            'pdo' => extension_loaded('PDO') ? (string) phpversion('PDO') : 'missing',
            'pdo_sqlite' => extension_loaded('pdo_sqlite') ? (string) phpversion('pdo_sqlite') : 'missing',
        ],
        'opcache_ini_cli' => [
            'opcache.enable_cli' => (string) ini_get('opcache.enable_cli'),
            'opcache.jit' => ((string) ini_get('opcache.jit')) === '' ? 'off' : (string) ini_get('opcache.jit'),
        ],
        'wrk_version' => $wrkVersion,
        'nginx_version' => $nginxVersion,
        'php_fpm_version' => $fpmVersion,
        'framework_versions' => $versions,
    ];
}

function benchFmt(float $value, int $decimals = 0): string
{
    return number_format($value, $decimals);
}

/** @param array<string, mixed> $data */
function benchRenderReport(array $data): string
{
    $options = $data['options'];
    $env = $data['environment'];
    $date = substr((string) $env['date'], 0, 10);
    $runtimeLabel = $options['runtime'] === 'fpm'
        ? "nginx + php-fpm ({$options['fpm_workers']} static workers, opcache on, JIT off, validate_timestamps=0, no preload)"
        : 'php -S built-in server (development sanity only, not production numbers)';
    $rerun = 'php bench/real.php --apps=' . implode(',', $options['apps'])
        . ' --scenarios=' . implode(',', $options['scenarios'])
        . ' --runs=' . $options['runs'] . ' --duration=' . $options['duration']
        . ' --warmup=' . $options['warmup'] . ' --connections=' . $options['connections']
        . ' --threads=' . $options['threads'] . ' --runtime=' . $options['runtime']
        . ' --fpm-workers=' . $options['fpm_workers'];
    if (((int) ($options['sweeps'] ?? 1)) > 1) {
        $rerun .= ' --sweeps=' . $options['sweeps'];
    }

    $out = [];
    $out[] = "# Stride real-HTTP benchmark — {$date}";
    $out[] = '';
    $out[] = '**Status:** measured on one machine with the harness in `bench/real.php`. Raw wrk output is in `bench/results/' . basename((string) $data['out_dir']) . '/raw/`; the machine-readable summary is `summary.json` next to this report. This file is generated from that JSON — numbers are not hand-copied.';
    $out[] = '';
    $out[] = '## Methodology';
    $out[] = '';
    $out[] = "- Workload tool: `wrk` ({$env['wrk_version']}), {$options['threads']} threads, {$options['connections']} connections.";
    $sweeps = (int) ($options['sweeps'] ?? 1);
    $out[] = "- Per app: endpoint verification over HTTP first (status + decoded JSON + S3 middleware headers), then a {$options['warmup']} warmup on S0, then {$options['runs']} measured runs of {$options['duration']} per scenario. Within each sweep, throughput and latency are medians across runs.";
    if ($sweeps > 1) {
        $out[] = "- The whole suite was repeated in {$sweeps} sweeps with a rotated app order. Reported throughput and latency are the median of the per-sweep medians; ranges and CV are computed across sweep medians. These ranges describe observed spread and are not confidence intervals.";
    }
    $out[] = "- Runtime: {$runtimeLabel}. Server: {$env['nginx_version']}; {$env['php_fpm_version']}.";
    $out[] = '- Database: SQLite file (`var/bench.sqlite`, 1,000 seeded rows from `bench/seed-db.php`), reseeded before the DB scenarios and before every S6 run. This isolates framework + PDO/SQLite cost; it is not a network-database result. S6 writes serialize on SQLite\'s single writer under default journal/synchronous settings, so S6 throughput mostly measures the database, not the framework.';
    $out[] = '- S7 (streaming/SSE) is omitted from this report: SSE semantics differ per framework and are covered by Stride\'s streaming example/tests instead.';
    $out[] = '- PHP opcache (CLI probe): `opcache.enable_cli=' . $env['opcache_ini_cli']['opcache.enable_cli'] . '`, `opcache.jit=' . $env['opcache_ini_cli']['opcache.jit'] . '`. Under FPM the pool enables opcache with JIT off (see above).';
    $out[] = '';
    $out[] = '## Environment';
    $out[] = '';
    $out[] = '| Key | Value |';
    $out[] = '|---|---|';
    $out[] = "| Date | {$env['date']} |";
    $out[] = "| Stride commit | `{$env['commit']}` |";
    $out[] = '| Source status | `' . (count($env['source_status'] ?? []) === 0 ? 'clean' : count($env['source_status']) . ' changed path(s); see summary.json') . '` |';
    $out[] = "| OS / kernel | {$env['uname']} |";
    $out[] = "| CPU | {$env['cpu']} ({$env['cores']} logical cores) |";
    $out[] = "| Governor | {$env['governor']} (turbo disabled: {$env['turbo_disabled']}; not changed for this run) |";
    $out[] = "| PHP | {$env['php_version']} ({$env['php_sapi_cli']}) |";
    $out[] = "| Extensions | opcache {$env['extensions']['opcache']}, PDO {$env['extensions']['pdo']}, pdo_sqlite {$env['extensions']['pdo_sqlite']} |";
    foreach ($env['framework_versions'] as $app => $versions) {
        $parts = [];
        foreach ($versions as $name => $version) {
            $parts[] = "{$name} {$version}";
        }
        $out[] = "| {$app} | " . implode(', ', $parts) . ' |';
    }
    $out[] = '';
    $out[] = $sweeps > 1
        ? '## Results (median of per-sweep medians, req/s)'
        : '## Results (median req/s across runs)';
    $out[] = '';
    $out[] = 'Latency percentiles are wrk\'s (it emits p50/p75/p90/p99, no p95). `errors` counts socket errors plus non-2xx responses, except S2i where 422 is the expected response. RSS sums per-process VmRSS over the server tree (nginx + php-fpm master/workers, or the `php -S` process) after the scenario runs; shared opcache pages are counted in every worker, so read RSS as relative, not absolute footprint.';
    $out[] = '';

    $scenarioLabels = [
        'S0' => 'S0 health',
        'S1' => 'S1 JSON route',
        'S2' => 'S2 validation (valid POST)',
        'S2i' => 'S2i validation (invalid POST → 422)',
        'S3' => 'S3 response/middleware semantics (non-equivalent fixtures)',
        'S4' => 'S4 DB single query',
        'S5' => 'S5 DB multiple queries (n=10)',
        'S6' => 'S6 DB write/transaction',
    ];
    foreach ($options['scenarios'] as $scenario) {
        $out[] = '### ' . ($scenarioLabels[$scenario] ?? $scenario);
        $out[] = '';
        $out[] = $sweeps > 1
            ? '| App | median req/s | sweep range req/s | CV across sweeps % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |'
            : '| App | median req/s | run range req/s | CV across runs % | median p50 ms | median p90 ms | median p99 ms | errors | RSS MiB |';
        $out[] = '|---|---:|---:|---:|---:|---:|---:|---:|---:|';
        foreach ($options['apps'] as $app) {
            $entry = $data['apps'][$app]['scenarios'][$scenario] ?? null;
            if ($entry === null) {
                $out[] = "| {$app} | — | — | — | — | — | — | — | — |";
                continue;
            }
            $agg = $entry['aggregate'];
            $errors = (int) $agg['socket_errors'] + ($scenario === 'S2i' ? 0 : (int) $agg['non_2xx']);
            $rssMiB = ((int) ($entry['rss_kib'] ?? 0)) / 1024;
            $out[] = '| ' . $app
                . ' | ' . benchFmt((float) $agg['median_req_per_sec'])
                . ' | ' . benchFmt((float) $agg['min_req_per_sec']) . '–' . benchFmt((float) $agg['max_req_per_sec'])
                . ' | ' . benchFmt((float) $agg['cv_percent'], 1)
                . ' | ' . benchFmt((float) $agg['median_p50_ms'], 2)
                . ' | ' . benchFmt((float) $agg['median_p90_ms'], 2)
                . ' | ' . benchFmt((float) $agg['median_p99_ms'], 2)
                . ' | ' . $errors
                . ' | ' . benchFmt($rssMiB, 1)
                . ' |';
        }
        $out[] = '';
    }

    if ($sweeps > 1) {
        $out[] = '## Cross-sweep spread';
        $out[] = '';
        $out[] = 'Each cell is the range of per-sweep medians (lowest–highest) for the same app/scenario. It is descriptive spread from the sweep blocks, not a confidence interval or proof that background load only moved results downward.';
        $out[] = '';
        $out[] = '| App | ' . implode(' | ', array_map(static fn (string $scenario): string => $scenario, $options['scenarios'])) . ' |';
        $out[] = '|---|' . str_repeat('---:|', count($options['scenarios']));
        foreach ($options['apps'] as $app) {
            $cells = [];
            foreach ($options['scenarios'] as $scenario) {
                $entry = $data['apps'][$app]['scenarios'][$scenario] ?? null;
                $summaries = $entry['sweeps'] ?? [];
                if ($summaries === []) {
                    $cells[] = '—';
                    continue;
                }
                $medians = array_map(static fn (array $summary): float => (float) $summary['aggregate']['median_req_per_sec'], $summaries);
                $cells[] = benchFmt(min($medians)) . '–' . benchFmt(max($medians));
            }
            $out[] = '| ' . $app . ' | ' . implode(' | ', $cells) . ' |';
        }
        $out[] = '';
    }

    $out[] = '## Caveats';
    $out[] = '';
    $out[] = '- One laptop-class machine (see Environment); numbers are not portable and include nginx/FPM and loopback costs.';
    if ($sweeps > 1) {
        $out[] = '- The machine was shared with desktop workloads during some sweeps; interference can raise or lower an observed sample. Use the sweep ranges to judge stability, and do not treat sweep blocks as a confidence interval.';
    }
    $out[] = '- Governor/turbo were recorded, not pinned; expect run-to-run variance (CV columns) and thermal effects on long runs.';
    $out[] = '- Fixtures are minimal by design: no auth, no ORM, no additional middleware beyond the S3 scenario, no TLS. S3 does not have equivalent middleware implementations across fixtures. Real apps spend more time in business logic and I/O.';
    $out[] = '- Symfony and Laravel DB access uses raw PDO (no Doctrine/Eloquent) to isolate framework overhead. Laravel runs with `php artisan optimize` (config/route/event/view caches), matching a production deployment.';
    $out[] = '- Stride worker mode is reported separately from FPM (see `bench/results/worker-*.md`); numbers here are per-request FPM/`php -S` only.';
    $out[] = '';
    $out[] = '## How to rerun';
    $out[] = '';
    $out[] = '```bash';
    $out[] = $rerun;
    $out[] = '```';
    $out[] = '';
    $out[] = 'Requirements: `wrk`, plus `nginx` and `php-fpm8.4` for `--runtime=fpm` (or use `--runtime=builtin` for a labelled dev sanity check). Fixture dependencies install automatically when `vendor/` is missing (disable with `--skip-install`).';
    $out[] = '';

    return implode("\n", $out);
}

/** @param array<string, mixed> $aggregate @return array<string, mixed> */
function benchSweepSummary(int $sweep, array $aggregate): array
{
    return [
        'sweep' => $sweep,
        'aggregate' => $aggregate,
    ];
}

/**
 * @param list<array<string, mixed>> $sweeps
 * @return array<string, mixed>
 */
function benchAggregateSweeps(array $sweeps): array
{
    $median = static function (array $values): float {
        sort($values);
        $count = count($values);
        if ($count === 0) {
            return 0.0;
        }

        return $count % 2 === 1
            ? (float) $values[intdiv($count, 2)]
            : ((float) $values[intdiv($count, 2) - 1] + (float) $values[intdiv($count, 2)]) / 2;
    };
    $rates = array_map(static fn (array $sweep): float => (float) $sweep['aggregate']['median_req_per_sec'], $sweeps);
    $mean = $rates === [] ? 0.0 : array_sum($rates) / count($rates);
    $variance = 0.0;
    foreach ($rates as $rate) {
        $variance += ($rate - $mean) ** 2;
    }
    $stdev = $rates === [] ? 0.0 : sqrt($variance / count($rates));
    $fieldMedian = static function (string $field) use ($sweeps, $median): float {
        return $median(array_map(static fn (array $sweep): float => (float) ($sweep['aggregate'][$field] ?? 0), $sweeps));
    };

    return [
        'sweeps' => count($sweeps),
        'runs' => array_sum(array_map(static fn (array $sweep): int => (int) ($sweep['aggregate']['runs'] ?? 0), $sweeps)),
        'median_req_per_sec' => $median($rates),
        'min_req_per_sec' => $rates === [] ? 0.0 : min($rates),
        'max_req_per_sec' => $rates === [] ? 0.0 : max($rates),
        'mean_req_per_sec' => $mean,
        'cv_percent' => $mean > 0 ? ($stdev / $mean) * 100 : 0.0,
        'median_p50_ms' => $fieldMedian('median_p50_ms'),
        'median_p90_ms' => $fieldMedian('median_p90_ms'),
        'median_p99_ms' => $fieldMedian('median_p99_ms'),
        'socket_errors' => array_sum(array_map(static fn (array $sweep): int => (int) ($sweep['aggregate']['socket_errors'] ?? 0), $sweeps)),
        'non_2xx' => array_sum(array_map(static fn (array $sweep): int => (int) ($sweep['aggregate']['non_2xx'] ?? 0), $sweeps)),
    ];
}

/**
 * Prepare, serve, verify and measure one fixture app.
 *
 * @param array<string, mixed> $options
 * @param callable(string): string $luaFor
 * @param list<string> $failures
 * @return array<string, mixed>
 */
function benchRunApp(string $app, array $options, string $repo, string $rawDir, string $wrkBin, callable $luaFor, array &$failures): array
{
    $appRoot = $repo . '/bench/apps/' . $app;
    $dbPath = $appRoot . '/var/bench.sqlite';
    // Prepare.
    if ($app === 'stride') {
        $build = benchRunCommand([PHP_BINARY, $repo . '/bin/stride', 'build', '--root', $appRoot], null, $repo);
        if ($build['code'] !== 0) {
            throw new RuntimeException("stride build failed for bench app:\n" . $build['stdout'] . $build['stderr']);
        }
        echo "  built stride artifact\n";
    }
    if (in_array($app, ['slim', 'symfony', 'stride', 'laravel'], true) && !$options['skipInstall'] && !is_file($appRoot . '/vendor/autoload.php')) {
        echo "  composer install ({$app})...\n";
        $install = benchRunCommand(['composer', 'install', '--no-interaction', '--prefer-dist'], null, $appRoot);
        if ($install['code'] !== 0) {
            throw new RuntimeException("composer install failed for {$app}:\n" . $install['stdout'] . $install['stderr']);
        }
    }
    if ($app === 'symfony') {
        $clear = benchRunCommand([PHP_BINARY, $appRoot . '/bin/console', 'cache:clear', '--env=prod'], benchEnv(['APP_ENV' => 'prod', 'APP_DEBUG' => '0']), $appRoot);
        if ($clear['code'] !== 0) {
            throw new RuntimeException("symfony cache:clear failed:\n" . $clear['stdout'] . $clear['stderr']);
        }
    }
    if ($app === 'laravel') {
        // Production-style bootstrap: config, route, event and view caches.
        $optimize = benchRunCommand([PHP_BINARY, $appRoot . '/artisan', 'optimize', '--quiet'], benchEnv(['APP_ENV' => 'production', 'APP_DEBUG' => '0']), $appRoot);
        if ($optimize['code'] !== 0) {
            throw new RuntimeException("laravel optimize failed:\n" . $optimize['stdout'] . $optimize['stderr']);
        }
    }

    benchSeedDb($dbPath, $repo);
    $server = benchStartApp($app, $appRoot, $options['runtime'], $options['fpmWorkers'], $repo);
    $baseUrl = $server['url'];
    echo "  serving at {$baseUrl} (runtime={$options['runtime']}, logs: {$server['runDir']})\n";
    $appData = ['scenarios' => []];
    try {
        benchWaitReady($baseUrl, $server['processes']);
        benchSeedDb($dbPath, $repo);
        benchVerify($options['scenarios'], $baseUrl);
        echo "  endpoints verified\n";
        if ($options['onlyVerify']) {
            return $appData;
        }

        $serverPids = static function () use ($server): array {
            $pids = [];
            foreach (benchServerPids($server['processes']) as $rootPid) {
                $pids = array_merge($pids, benchProcessTree($rootPid));
            }

            return array_values(array_unique($pids));
        };

        // Warmup on S0 (recorded in the raw file, not the summary).
        $warm = benchRunWrk($wrkBin, $baseUrl . '/health', $options, null, $options['warmup']);
        file_put_contents($rawDir . '/' . $app . '-warmup.txt', $warm['raw'] . "\n");
        echo '  warmup done (rss ' . benchRssKiB($serverPids()) . " KiB)\n";

        foreach ($options['scenarios'] as $scenario) {
            $def = benchScenarioDef($scenario);
            $script = isset($def['body']) ? $luaFor((string) $def['body']) : null;
            if (in_array($scenario, ['S4', 'S5', 'S6'], true)) {
                benchSeedDb($dbPath, $repo);
            }
            $runs = [];
            $rawAll = '';
            $cpuBefore = benchCpuSeconds($serverPids());
            for ($i = 1; $i <= $options['runs']; $i++) {
                if ($scenario === 'S6') {
                    benchSeedDb($dbPath, $repo);
                }
                $run = benchRunWrk($wrkBin, $baseUrl . $def['path'], $options, $script, $options['duration']);
                $rawAll .= "=== run {$i} ===\n" . $run['raw'] . "\n";
                unset($run['raw']);
                $runs[] = $run;
            }
            $cpuAfter = benchCpuSeconds($serverPids());
            file_put_contents($rawDir . '/' . $app . '-' . $scenario . '.txt', $rawAll);
            $aggregate = benchAggregate($runs);
            $appData['scenarios'][$scenario] = [
                'aggregate' => $aggregate,
                'runs' => $runs,
                'rss_kib' => benchRssKiB($serverPids()),
                'cpu_seconds' => round($cpuAfter - $cpuBefore, 3),
            ];
            $note = '';
            if ((int) $aggregate['socket_errors'] > 0) {
                $note = ' SOCKET-ERRORS';
                $failures[] = "{$app} {$scenario}: {$aggregate['socket_errors']} socket errors";
            }
            if (($def['expect_non_2xx'] ?? false) !== true && (int) $aggregate['non_2xx'] > 0) {
                $note .= ' NON-2XX';
                $failures[] = "{$app} {$scenario}: {$aggregate['non_2xx']} non-2xx responses";
            }
            if ((float) $aggregate['cv_percent'] > 20.0) {
                $note .= ' CV>20%';
            }
            printf(
                "  %s median %s req/s (min %s, max %s, CV %.1f%%)%s\n",
                $scenario,
                benchFmt((float) $aggregate['median_req_per_sec']),
                benchFmt((float) $aggregate['min_req_per_sec']),
                benchFmt((float) $aggregate['max_req_per_sec']),
                (float) $aggregate['cv_percent'],
                $note,
            );
        }
    } finally {
        // Processes are [nginx, php-fpm] for the fpm runtime and [php -S]
        // for builtin: stop nginx gracefully (QUIT) before php-fpm (TERM).
        foreach ($server['processes'] as $index => $process) {
            $last = $index === count($server['processes']) - 1;
            benchStopProcess($process, $last ? 15 : 3);
        }
    }
    return $appData;
}

function benchMain(array $argv): int
{
    $options = benchParseArgs($argv);
    $repo = dirname(__DIR__);
    $date = date('Y-m-d');
    $outDir = $options['out'] ?? $repo . '/bench/results/' . $date . '-real';
    if (!$options['onlyVerify'] && !str_starts_with($outDir, '/')) {
        $outDir = getcwd() . '/' . $outDir;
    }
    $rawDir = $outDir . '/raw';
    if (!$options['onlyVerify'] && !is_dir($rawDir) && !mkdir($rawDir, 0777, true) && !is_dir($rawDir)) {
        throw new RuntimeException("cannot create output directory {$rawDir}");
    }

    $wrkBin = trim((string) shell_exec('command -v wrk 2>/dev/null'));
    if (!$options['onlyVerify'] && ($wrkBin === '' || !is_executable($wrkBin))) {
        throw new RuntimeException('wrk not found: install wrk (see bench/README.md)');
    }

    // POST scripts for wrk.
    $scriptDir = sys_get_temp_dir() . '/stride-real-scripts-' . getmypid();
    if (!$options['onlyVerify'] && !is_dir($scriptDir)) {
        mkdir($scriptDir, 0777, true);
    }
    $luaFor = static function (string $body) use ($scriptDir): string {
        $path = $scriptDir . '/wrk-' . md5($body) . '.lua';
        file_put_contents($path, "wrk.method = \"POST\"\nwrk.headers[\"Content-Type\"] = \"application/json\"\nwrk.body = '" . $body . "'\n");

        return $path;
    };

    $failures = [];
    $sweeps = max(1, (int) $options['sweeps']);
    $data = [
        'options' => [
            'apps' => $options['apps'],
            'scenarios' => $options['scenarios'],
            'runs' => $options['runs'],
            'duration' => $options['duration'],
            'warmup' => $options['warmup'],
            'connections' => $options['connections'],
            'threads' => $options['threads'],
            'runtime' => $options['runtime'],
            'fpm_workers' => $options['fpmWorkers'],
            'sweeps' => $sweeps,
        ],
        'environment' => benchEnvironment($repo, $options['apps']),
        'out_dir' => basename($outDir),
        'apps' => [],
    ];

    $merged = [];
    for ($sweep = 1; $sweep <= $sweeps; $sweep++) {
        $order = $options['apps'];
        if ($sweeps > 1) {
            // Rotate the app order per sweep so background noise on the machine
            // is spread across frameworks instead of always hitting the first.
            $shift = ($sweep - 1) % count($order);
            $order = array_merge(array_slice($order, $shift), array_slice($order, 0, $shift));
        }
        foreach ($order as $app) {
            echo $sweeps > 1 ? "== {$app} (sweep {$sweep}/{$sweeps}) ==\n" : "== {$app} ==\n";
            $sweepRaw = $rawDir;
            if ($sweeps > 1) {
                $sweepRaw = $rawDir . '/sweep-' . $sweep;
                if (!is_dir($sweepRaw) && !mkdir($sweepRaw, 0777, true) && !is_dir($sweepRaw)) {
                    throw new RuntimeException("cannot create raw directory {$sweepRaw}");
                }
            }
            $appData = benchRunApp($app, $options, $repo, $sweepRaw, $wrkBin, $luaFor, $failures);
            if ($sweeps === 1) {
                $merged[$app] = $appData;
                continue;
            }
            $merged[$app] ??= ['scenarios' => []];
            foreach ($appData['scenarios'] as $scenario => $entry) {
                $summary = benchSweepSummary($sweep, $entry['aggregate']);
                $merged[$app]['scenarios'][$scenario]['sweeps'][] = $summary + [
                    'rss_kib' => $entry['rss_kib'],
                    'cpu_seconds' => $entry['cpu_seconds'],
                    'runs' => $entry['runs'],
                ];
                $sweepEntries = $merged[$app]['scenarios'][$scenario]['sweeps'];
                $merged[$app]['scenarios'][$scenario]['aggregate'] = benchAggregateSweeps($sweepEntries);
                $rssValues = array_map(static fn (array $sweep): int => (int) $sweep['rss_kib'], $sweepEntries);
                sort($rssValues);
                $middle = intdiv(count($rssValues), 2);
                $merged[$app]['scenarios'][$scenario]['rss_kib'] = count($rssValues) % 2 === 1
                    ? $rssValues[$middle]
                    : (int) round(($rssValues[$middle - 1] + $rssValues[$middle]) / 2);
                $cpuValues = array_map(static fn (array $sweep): float => (float) $sweep['cpu_seconds'], $sweepEntries);
                sort($cpuValues);
                $middle = intdiv(count($cpuValues), 2);
                $merged[$app]['scenarios'][$scenario]['cpu_seconds'] = count($cpuValues) % 2 === 1
                    ? $cpuValues[$middle]
                    : ($cpuValues[$middle - 1] + $cpuValues[$middle]) / 2;
            }
        }
    }
    if ($options['onlyVerify']) {
        echo "\nall selected endpoints verified; no benchmark report written\n";
        return 0;
    }
    $data['apps'] = $merged;

    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    file_put_contents($outDir . '/summary.json', $json);
    $report = benchRenderReport($data);
    file_put_contents($outDir . '/report.md', $report);
    $datedReport = dirname($outDir) . '/' . $date . '-real-bench.md';
    file_put_contents($datedReport, $report);
    echo "\nwrote {$outDir}/summary.json\nwrote {$datedReport}\n";

    if ($failures !== []) {
        echo "\nFAILURES:\n";
        foreach ($failures as $failure) {
            echo "  - {$failure}\n";
        }

        return 1;
    }

    return 0;
}

try {
    exit(benchMain($argv ?? []));
} catch (Throwable $error) {
    fwrite(STDERR, 'error: ' . $error->getMessage() . "\n");

    exit(1);
}
