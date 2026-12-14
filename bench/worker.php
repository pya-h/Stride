<?php

declare(strict_types=1);

// Load check for the experimental worker: boot the skeleton once per worker
// process, then drive N sequential keep-alive GET /health requests over one
// loopback socket and report throughput plus RSS before/after.
//
//   php -d extension=ext/target/release/libstride_ext.so bench/worker.php [requests] [workers]
//
// One connection means one worker serves every request (the loop is
// single-threaded per process), so this measures loopback + kernel + handler,
// not multi-connection throughput.

require dirname(__DIR__) . '/src/autoload.php';

use Stride\Compiler\Compiler;

$requests = (int) ($argv[1] ?? 100_000);
$workers = (int) ($argv[2] ?? 2);
if ($requests < 1 || $workers < 1) {
    fwrite(STDERR, "usage: bench/worker.php [requests] [workers]\n");
    exit(2);
}

$repo = dirname(__DIR__);
$extension = getenv('STRIDE_EXTENSION');
if (!is_string($extension) || $extension === '') {
    foreach (["{$repo}/ext/target/release/libstride_ext.so", "{$repo}/ext/target/release/libstride_ext.dylib"] as $candidate) {
        if (is_file($candidate)) {
            $extension = $candidate;
            break;
        }
    }
}
if (!is_string($extension) || !is_file($extension)) {
    fwrite(STDERR, "error: stride extension not found; build ext/ or set STRIDE_EXTENSION\n");
    exit(1);
}

$root = sys_get_temp_dir() . '/stride-worker-bench-' . getmypid();
$remove = static function (string $directory) use (&$remove): void {
    if (!is_dir($directory)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($directory);
};
register_shutdown_function(static function () use ($root, $remove): void {
    $remove($root);
});

$copy = static function (string $source, string $destination) use (&$copy): void {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($iterator as $item) {
        $relative = substr($item->getPathname(), strlen($source) + 1);
        $target = $destination . '/' . $relative;
        if ($item->isDir()) {
            if ($relative === 'var' || str_starts_with($relative, 'var/')) {
                continue;
            }
            if (!is_dir($target)) {
                mkdir($target, 0777, true);
            }
            continue;
        }
        if (str_starts_with($relative, 'var/')) {
            continue;
        }
        if (!is_dir(dirname($target))) {
            mkdir(dirname($target), 0777, true);
        }
        copy($item->getPathname(), $target);
    }
};
if (!mkdir($root, 0777, true) && !is_dir($root)) {
    fwrite(STDERR, "error: cannot create {$root}\n");
    exit(1);
}
$copy($repo . '/skeleton', $root);

$config = require $root . '/config/app.php';
$result = (new Compiler($root, $config))->compile();
if (!$result->ok()) {
    fwrite(STDERR, "error: skeleton failed to compile\n");
    exit(1);
}
$cache = $root . '/var/cache/stride';
if (!is_dir($cache)) {
    mkdir($cache, 0777, true);
}
foreach (['app.php' => $result->appFile, 'routes.json' => $result->routesJson, 'manifest.php' => $result->manifestFile, 'preload.php' => $result->preloadFile] as $name => $contents) {
    file_put_contents($cache . '/' . $name, $contents);
}

$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($probe === false) {
    fwrite(STDERR, "error: cannot allocate a port: {$error}\n");
    exit(1);
}
$portName = (string) stream_socket_get_name($probe, false);
fclose($probe);
$port = (int) substr($portName, strrpos($portName, ':') + 1);

$environment = getenv();
$environment['STRIDE_AUTOLOAD'] = $repo . '/src/autoload.php';
$environment['STRIDE_HOST'] = '127.0.0.1';
$environment['STRIDE_PORT'] = (string) $port;
$environment['STRIDE_WORKERS'] = (string) $workers;

$process = proc_open(
    [PHP_BINARY, '-d', 'extension=' . $extension, $root . '/server.php'],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    $root,
    $environment,
);
if (!is_resource($process)) {
    fwrite(STDERR, "error: cannot start the worker\n");
    exit(1);
}

/** @return list<int> supervisor pid plus its worker children */
function workerPids(int $supervisor): array
{
    $pids = [$supervisor];
    $children = @glob("/proc/{$supervisor}/task/*/children");
    if (is_array($children)) {
        foreach ($children as $file) {
            $list = @file_get_contents($file);
            if (is_string($list)) {
                foreach (preg_split('/\s+/', trim($list)) ?: [] as $pid) {
                    if ($pid !== '') {
                        $pids[] = (int) $pid;
                    }
                }
            }
        }
    }

    return $pids;
}

function rssKiB(array $pids): int
{
    $total = 0;
    foreach ($pids as $pid) {
        $status = @file_get_contents("/proc/{$pid}/status");
        if (is_string($status) && preg_match('/^VmRSS:\s+(\d+) kB/m', $status, $match) === 1) {
            $total += (int) $match[1];
        }
    }

    return $total;
}

$supervisorPid = proc_get_status($process)['pid'];
$socket = false;
for ($attempt = 0; $attempt < 100 && $socket === false; $attempt++) {
    $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $error, 1);
    if ($socket === false) {
        usleep(50_000);
    }
}
if (!is_resource($socket)) {
    fwrite(STDERR, "error: worker did not start\n");
    proc_terminate($process, 9);
    proc_close($process);
    exit(1);
}
stream_set_timeout($socket, 10);

/** @param resource $socket */
function exchange($socket): bool
{
    fwrite($socket, "GET /health HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
    $buffer = '';
    while (!str_contains($buffer, "\r\n\r\n")) {
        $chunk = fread($socket, 4096);
        if ($chunk === false || $chunk === '') {
            return false;
        }
        $buffer .= $chunk;
    }
    [$head, $body] = explode("\r\n\r\n", $buffer, 2);
    $length = 0;
    foreach (explode("\r\n", $head) as $line) {
        if (stripos($line, 'content-length:') === 0) {
            $length = (int) trim(substr($line, strlen('content-length:')));
        }
    }
    while (strlen($body) < $length) {
        $chunk = fread($socket, 4096);
        if ($chunk === false || $chunk === '') {
            return false;
        }
        $body .= $chunk;
    }

    return str_contains($head, ' 200 ');
}

// warm up, then baseline RSS with the boot-once app resident
for ($i = 0; $i < 200; $i++) {
    exchange($socket);
}
$pids = workerPids($supervisorPid);
$rssBefore = rssKiB($pids);

$started = hrtime(true);
$failed = 0;
for ($i = 0; $i < $requests; $i++) {
    if (!exchange($socket)) {
        $failed++;
    }
}
$elapsed = (hrtime(true) - $started) / 1e9;
fclose($socket);

$rssAfter = rssKiB($pids);

proc_terminate($process, SIGTERM);
$exit = -1;
for ($attempt = 0; $attempt < 100; $attempt++) {
    $status = proc_get_status($process);
    if (!$status['running']) {
        $exit = (int) $status['exitcode'];
        break;
    }
    usleep(50_000);
}
proc_close($process);

printf("requests:    %d (%d workers, one keep-alive connection)\n", $requests, $workers);
printf("elapsed:     %.2f s\n", $elapsed);
printf("throughput:  %s req/s\n", number_format($requests / $elapsed));
printf("failed:      %d\n", $failed);
printf("rss before:  %s KiB (supervisor + workers)\n", number_format($rssBefore));
printf("rss after:   %s KiB (delta %+s KiB)\n", number_format($rssAfter), number_format($rssAfter - $rssBefore));
printf("exit:        %d\n", $exit);

exit($failed === 0 && $exit === 0 ? 0 : 1);
