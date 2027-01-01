<?php

declare(strict_types=1);

namespace Stride\Tests\Integration;

use App\AppModule;
use Stride\Application;

use function Stride\Tests\assertSame;
use function Stride\Tests\assertThrows;
use function Stride\Tests\assertTrue;
use function Stride\Tests\buildProject;
use function Stride\Tests\buildSkeleton;
use function Stride\Tests\fail;
use function Stride\Tests\repositoryRoot;
use function Stride\Tests\tempDirectory;
use function Stride\Tests\test;
use function Stride\Tests\writeFiles;

function workerExtensionPath(): ?string
{
    if (!extension_loaded('stride')) {
        return null;
    }

    $candidates = [
        repositoryRoot() . '/ext/target/release/libstride_ext.so',
        repositoryRoot() . '/ext/target/release/libstride_ext.dylib',
        ini_get('extension_dir') . '/libstride_ext.so',
        ini_get('extension_dir') . '/libstride_ext.dylib',
        ini_get('extension_dir') . '/stride.so',
        ini_get('extension_dir') . '/stride.dylib',
    ];
    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }

    return null;
}

function workerFreePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($socket === false) {
        fail('cannot allocate a port: ' . $error);
    }
    $name = stream_socket_get_name($socket, false);
    fclose($socket);

    return (int) substr((string) $name, strrpos((string) $name, ':') + 1);
}

/**
 * @param list<string> $command
 * @param array<string, mixed> $environment
 * @return array{0: resource, 1: string}
 */
function workerSpawn(array $command, array $environment, string $cwd): array
{
    $stderrFile = tempDirectory('worker-stderr') . '/stderr.log';
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', '/dev/null', 'w'],
        2 => ['file', $stderrFile, 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes, $cwd, $environment);
    if (!is_resource($process)) {
        fail('cannot start worker process');
    }

    return [$process, $stderrFile];
}

/** @param resource $process */
function workerStop($process): int
{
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
    if ($exit === -1) {
        proc_terminate($process, 9);
        usleep(100_000);
    }
    proc_close($process);

    return $exit;
}

/** @return resource */
function workerConnect(int $port)
{
    $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errno, $error, 2);
    if (!is_resource($socket)) {
        fail('cannot connect to worker on port ' . $port . ': ' . $error);
    }

    return $socket;
}

/**
 * @param resource $socket
 * @return array{0: int, 1: array<string, string>, 2: string}
 */
function workerRead($socket, bool $expectBody = true): array
{
    stream_set_timeout($socket, 3);
    $buffer = '';
    while (!str_contains($buffer, "\r\n\r\n")) {
        $chunk = fread($socket, 4096);
        if ($chunk === false || $chunk === '') {
            fail('worker closed the connection mid-response: ' . $buffer);
        }
        $buffer .= $chunk;
    }

    [$head, $body] = explode("\r\n\r\n", $buffer, 2);
    $lines = explode("\r\n", $head);
    $status = 0;
    if (preg_match('#^HTTP/\S+\s+(\d{3})#', $lines[0], $match) === 1) {
        $status = (int) $match[1];
    }
    $headers = [];
    foreach (array_slice($lines, 1) as $line) {
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $headers[strtolower(trim($name))] = trim($value);
        }
    }

    $chunked = str_contains(strtolower($headers['transfer-encoding'] ?? ''), 'chunked');
    if ($expectBody && $chunked) {
        while (($decoded = workerDecodeChunked($body)) === null) {
            $chunk = fread($socket, 4096);
            if ($chunk === false || $chunk === '') {
                fail('worker closed the connection mid-chunked body: ' . $body);
            }
            $body .= $chunk;
        }

        return [$status, $headers, $decoded];
    }

    $length = $expectBody ? (int) ($headers['content-length'] ?? 0) : 0;
    while (strlen($body) < $length) {
        $chunk = fread($socket, 4096);
        if ($chunk === false || $chunk === '') {
            fail('worker closed the connection mid-body');
        }
        $body .= $chunk;
    }

    return [$status, $headers, substr($body, 0, $length)];
}

function workerDecodeChunked(string $data): ?string
{
    $decoded = '';
    $offset = 0;
    $length = strlen($data);
    while (true) {
        $lineEnd = strpos($data, "\r\n", $offset);
        if ($lineEnd === false) {
            return null;
        }
        $sizeText = trim(explode(';', substr($data, $offset, $lineEnd - $offset), 2)[0]);
        if ($sizeText === '' || ctype_xdigit($sizeText) === false) {
            fail('malformed chunk size in: ' . $data);
        }
        $size = (int) hexdec($sizeText);
        $offset = $lineEnd + 2;
        if ($size === 0) {
            return $length >= $offset + 2 ? $decoded : null;
        }
        if ($length < $offset + $size + 2) {
            return null;
        }
        $decoded .= substr($data, $offset, $size);
        if (substr($data, $offset + $size, 2) !== "\r\n") {
            fail('missing chunk terminator in: ' . $data);
        }
        $offset += $size + 2;
    }
}

/**
 * @param resource $socket
 * @return array{0: int, 1: array<string, string>, 2: string}
 */
function workerExchange($socket, string $raw, bool $expectBody = true): array
{
    fwrite($socket, $raw);

    return workerRead($socket, $expectBody);
}

/** @return array{0: int, 1: array<string, string>, 2: string} */
function workerOnce(int $port, string $raw, bool $expectBody = true): array
{
    $socket = workerConnect($port);
    try {
        return workerExchange($socket, $raw, $expectBody);
    } finally {
        fclose($socket);
    }
}

function workerWaitReady(int $port, string $stderrFile): void
{
    for ($attempt = 0; $attempt < 80; $attempt++) {
        try {
            [$status] = workerOnce($port, "GET /health HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
            assertSame(200, $status, 'worker did not become ready: ' . (string) @file_get_contents($stderrFile));

            return;
        } catch (\Throwable) {
            usleep(50_000);
        }
    }

    fail('worker did not start: ' . (string) @file_get_contents($stderrFile));
}

test('the worker serves the skeleton with forked workers and shuts down on SIGTERM', function (): void {
    $extension = workerExtensionPath();
    if ($extension === null || !function_exists('pcntl_fork')) {
        return;
    }

    $root = buildSkeleton();
    $port = workerFreePort();
    $environment = getenv();
    $environment['STRIDE_AUTOLOAD'] = repositoryRoot() . '/src/autoload.php';
    $environment['STRIDE_HOST'] = '127.0.0.1';
    $environment['STRIDE_PORT'] = (string) $port;
    $environment['STRIDE_WORKERS'] = '2';

    [$process, $stderrFile] = workerSpawn(
        [PHP_BINARY, '-d', 'extension=' . $extension, $root . '/server.php'],
        $environment,
        $root,
    );

    try {
        workerWaitReady($port, $stderrFile);

        // one keep-alive socket, three requests with different request scope
        $socket = workerConnect($port);
        [$status, $headers] = workerExchange($socket, "GET /health HTTP/1.1\r\nHost: x\r\n\r\n");
        assertSame(200, $status);
        assertTrue(isset($headers['x-request-id']));

        $auth = "Host: x\r\nX-Api-Key: dev-key\r\n";
        [, , $body] = workerExchange($socket, "GET /users/me HTTP/1.1\r\n{$auth}X-User-Id: 7\r\n\r\n");
        assertSame('{"id":7}', $body);
        [, , $body] = workerExchange($socket, "GET /users/me HTTP/1.1\r\n{$auth}\r\n");
        assertSame('{"id":0}', $body, 'request-scoped header leaked into the next request');

        $payload = '{"name":"Ada","email":"ada@example.com","age":30}';
        [$status, , $body] = workerExchange(
            $socket,
            "POST /users HTTP/1.1\r\nHost: x\r\nContent-Type: application/json\r\nContent-Length: "
            . strlen($payload) . "\r\nConnection: close\r\n\r\n" . $payload,
        );
        fclose($socket);
        assertSame(201, $status);
        assertTrue(str_contains($body, '"name":"Ada"'));

        [$status, , $body] = workerOnce($port, "GET /boom HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        assertSame(404, $status);

        // malformed framing is answered by the loop; the worker stays alive
        [$status] = workerOnce($port, "NOPE\r\n\r\n");
        assertSame(400, $status);
        $chunkedPayload = '{"name":"Chunked","email":"chunked@example.com","age":31}';
        [$status, , $body] = workerOnce(
            $port,
            "POST /users HTTP/1.1\r\nHost: x\r\nContent-Type: application/json\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n"
            . dechex(strlen($chunkedPayload)) . "\r\n" . $chunkedPayload . "\r\n0\r\n\r\n",
        );
        assertSame(201, $status, 'chunked request bodies must be decoded and dispatched');
        assertTrue(str_contains($body, '"name":"Chunked"'));
        [$status, $getHeaders, $body] = workerOnce($port, "GET /health HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        assertSame(200, $status);
        assertSame('{"status":"ok"}', $body);

        [$status, $headHeaders, $headBody] = workerOnce(
            $port,
            "HEAD /health HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n",
            false,
        );
        assertSame(200, $status);
        assertSame('', $headBody);
        assertSame(
            $getHeaders['content-length'],
            $headHeaders['content-length'] ?? null,
            'a worker HEAD keeps the GET representation length',
        );
    } finally {
        $exit = workerStop($process);
    }

    assertSame(0, $exit, 'worker did not shut down cleanly: ' . (string) @file_get_contents($stderrFile));
});

test('a throwing worker handler returns 500 and the worker keeps serving', function (): void {
    $extension = workerExtensionPath();
    if ($extension === null) {
        return;
    }

    $root = tempDirectory('worker-handler');
    writeFiles($root, [
        'handler.php' => "<?php\n\ndeclare(strict_types=1);\n\n"
            . "\\Stride\\Rt\\Server::run(static function (array \$request): array {\n"
            . "    if ((\$request['path'] ?? '') === '/boom') {\n"
            . "        throw new RuntimeException('kaboom');\n"
            . "    }\n"
            . "    return [200, [['content-type', 'text/plain; charset=utf-8']], 'fine'];\n"
            . "}, '127.0.0.1', (int) \$argv[1], []);\n",
    ]);
    $port = workerFreePort();
    [$process, $stderrFile] = workerSpawn(
        [PHP_BINARY, '-d', 'extension=' . $extension, $root . '/handler.php', (string) $port],
        getenv(),
        $root,
    );

    try {
        for ($attempt = 0; $attempt < 80; $attempt++) {
            try {
                [$status, , $body] = workerOnce($port, "GET /fine HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
                assertSame(200, $status);
                assertSame('fine', $body);
                break;
            } catch (\Throwable) {
                if ($attempt === 79) {
                    fail('direct worker did not start: ' . (string) @file_get_contents($stderrFile));
                }
                usleep(50_000);
            }
        }

        [$status] = workerOnce($port, "GET /boom HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        assertSame(500, $status);

        [$status, , $body] = workerOnce($port, "GET /fine HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        assertSame(200, $status, 'the next request must not inherit the thrown exception');
        assertSame('fine', $body);
    } finally {
        $exit = workerStop($process);
    }

    assertSame(0, $exit);
});

test('stride serve boots the skeleton through the CLI', function (): void {
    $extension = workerExtensionPath();
    if ($extension === null) {
        return;
    }

    $root = buildSkeleton();
    $port = workerFreePort();
    [$process, $stderrFile] = workerSpawn(
        [
            PHP_BINARY, '-d', 'extension=' . $extension, repositoryRoot() . '/bin/stride', 'serve',
            '--root', $root, '--host', '127.0.0.1', '--port', (string) $port, '--workers', '1',
        ],
        getenv(),
        repositoryRoot(),
    );

    try {
        workerWaitReady($port, $stderrFile);
        [$status, , $body] = workerOnce($port, "GET /health HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        assertSame(200, $status);
        assertSame('{"status":"ok"}', $body);
    } finally {
        $exit = workerStop($process);
    }

    assertSame(0, $exit, 'stride serve did not shut down cleanly: ' . (string) @file_get_contents($stderrFile));
});

test('worker drains streamed responses and survives an abandoned large one', function (): void {
    $extension = workerExtensionPath();
    if ($extension === null) {
        return;
    }

    [$root, $result] = buildProject('worker-stream', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(controllers: [C::class])]
final class AppModule
{
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;
use Stride\Http\Response as HttpResponse;

#[Controller('')]
final class C
{
    #[Get('/ok')]
    public function ok(): array
    {
        return ['ok' => true];
    }

    #[Get('/stream')]
    public function stream(): HttpResponse
    {
        return HttpResponse::stream((function () {
            yield 'a-';
            yield 'b-';
            yield 'c';
        })());
    }

    #[Get('/timed')]
    public function timed(): HttpResponse
    {
        return HttpResponse::stream((static function (): \Generator {
            yield 'one';
            usleep(300_000);
            yield 'two';
        })());
    }

    #[Get('/big')]
    public function big(): HttpResponse
    {
        return HttpResponse::stream((function () {
            $chunk = str_repeat('x', 8192);
            for ($i = 0; $i < 4000; $i++) {
                yield $chunk;
            }
        })());
    }
}
PHP,
    ], ['worker' => ['write_timeout_ms' => 150]]);
    writeFiles($root, [
        'server.php' => "<?php\n\ndeclare(strict_types=1);\n\nrequire " . var_export(repositoryRoot() . '/src/autoload.php', true) . ";\n"
            . '\\Stride\\Application::create(' . var_export($result->graph->appModule, true) . ", root: __DIR__)\n"
            . "    ->serve(host: '127.0.0.1', port: (int) \$argv[1], workers: 1, runtime: 'native');\n",
    ]);

    $port = workerFreePort();
    [$process, $stderrFile] = workerSpawn(
        [PHP_BINARY, '-d', 'extension=' . $extension, $root . '/server.php', (string) $port],
        getenv(),
        $root,
    );

    try {
        for ($attempt = 0; $attempt < 80; $attempt++) {
            try {
                [$status] = workerOnce($port, "GET /ok HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
                assertSame(200, $status);
                break;
            } catch (\Throwable) {
                if ($attempt === 79) {
                    fail('stream worker did not start: ' . (string) @file_get_contents($stderrFile));
                }
                usleep(50_000);
            }
        }

        [$status, $streamHeaders, $body] = workerOnce($port, "GET /stream HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        assertSame(200, $status);
        assertSame('chunked', $streamHeaders['transfer-encoding'] ?? null);
        assertTrue(!isset($streamHeaders['content-length']), 'streamed response must be chunk-framed');
        assertSame('a-b-c', $body, 'worker must stream chunks incrementally, in order');

        // first chunk must reach the socket before the generator finishes
        $socket = workerConnect($port);
        fwrite($socket, "GET /timed HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        stream_set_timeout($socket, 2);
        $startedAt = microtime(true);
        $raw = '';
        while (!str_contains($raw, "3\r\none\r\n")) {
            $piece = fread($socket, 4096);
            if ($piece === false || $piece === '') {
                fail('timed stream closed before the first chunk: ' . $raw);
            }
            $raw .= $piece;
        }
        $firstChunkSeconds = microtime(true) - $startedAt;
        assertTrue($firstChunkSeconds < 0.25, 'first stream chunk was buffered: ' . $firstChunkSeconds . 's');
        while (!str_ends_with($raw, "0\r\n\r\n")) {
            $piece = fread($socket, 4096);
            if ($piece === false || $piece === '') {
                fail('timed stream closed before the end: ' . $raw);
            }
            $raw .= $piece;
        }
        fclose($socket);

        // abandon a 32 MiB streamed response mid-write: the write timeout
        // drops the connection; it must not kill or wedge the worker
        $socket = workerConnect($port);
        fwrite($socket, "GET /big HTTP/1.1\r\nHost: x\r\n\r\n");
        stream_set_timeout($socket, 5);
        $first = fread($socket, 4096);
        assertTrue(is_string($first) && $first !== '', 'large response never started');
        sleep(2);
        fclose($socket);

        [$status, , $body] = workerOnce($port, "GET /ok HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
        assertSame(200, $status, 'worker did not survive the abandoned response');
        assertSame('{"ok":true}', $body);
    } finally {
        $exit = workerStop($process);
    }

    assertSame(0, $exit);
});

test('native workers recycle after the RSS threshold and the supervisor respawns them', function (): void {
    $extension = workerExtensionPath();
    if ($extension === null || !function_exists('pcntl_fork')) {
        return;
    }
    if (!is_readable('/proc/self/status')) {
        return;
    }

    [$root, $result] = buildProject('worker-rss', [
        'app/AppModule.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Module;

#[Module(controllers: [C::class])]
final class AppModule
{
}
PHP,
        'app/C.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace {{NS}};

use Stride\Attributes\Controller;
use Stride\Attributes\Get;

#[Controller('')]
final class C
{
    #[Get('/pid')]
    public function pid(): array
    {
        return ['pid' => getmypid()];
    }
}
PHP,
    ]);
    writeFiles($root, [
        'server.php' => "<?php\n\ndeclare(strict_types=1);\n\nrequire " . var_export(repositoryRoot() . '/src/autoload.php', true) . ";\n"
            . "\$port = (int) \$argv[1];\n"
            . '\\Stride\\Application::create(' . var_export($result->graph->appModule, true) . ", root: __DIR__)\n"
            . "    ->serve(host: '127.0.0.1', port: \$port, workers: 2, runtime: 'native', options: new \\Stride\\Server\\ServerOptions(\n"
            . "        host: '127.0.0.1', port: \$port, workers: 2, maxRssBytes: 1,\n"
            . "    ));\n",
    ]);

    $port = workerFreePort();
    [$process, $stderrFile] = workerSpawn(
        [PHP_BINARY, '-d', 'extension=' . $extension, $root . '/server.php', (string) $port],
        getenv(),
        $root,
    );

    try {
        $pids = [];
        for ($i = 0; $i < 4; $i++) {
            $lastError = '';
            for ($attempt = 0; $attempt < 100; $attempt++) {
                try {
                    [$status, , $body] = workerOnce($port, "GET /pid HTTP/1.1\r\nHost: x\r\nConnection: close\r\n\r\n");
                    assertSame(200, $status);
                    $decoded = json_decode($body, true);
                    assertTrue(is_array($decoded) && is_int($decoded['pid'] ?? null));
                    $pids[] = $decoded['pid'];
                    break;
                } catch (\Throwable $error) {
                    $lastError = $error->getMessage();
                    usleep(20_000);
                    if ($attempt === 99) {
                        fail('recycled worker never respawned: ' . $lastError . ' ' . (string) @file_get_contents($stderrFile));
                    }
                }
            }
        }
        assertTrue(
            count(array_unique($pids)) >= 3,
            'each recycled worker should respawn with a fresh process: ' . implode(',', $pids),
        );
    } finally {
        $exit = workerStop($process);
    }

    assertSame(0, $exit, 'supervisor did not shut down cleanly: ' . (string) @file_get_contents($stderrFile));
});

test('serve explains the missing native extension', function (): void {
    if (extension_loaded('stride')) {
        return;
    }

    $app = Application::create(AppModule::class, root: buildSkeleton());
    $error = assertThrows(\RuntimeException::class, static fn () => $app->serve(port: 0, runtime: 'native'));
    assertTrue(str_contains($error->getMessage(), 'stride extension'));
});
