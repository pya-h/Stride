<?php

declare(strict_types=1);

namespace Stride\Async;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * NTS-compatible pre-forked IPC worker pool using ext-pcntl and Unix socket
 * pairs. Runs #[ParallelTask] classes truly in parallel across OS CPU cores
 * without requiring ZTS PHP or third-party extensions.
 */
final class ProcessThreadPool implements ThreadPool
{
    private const HEADER_BYTES = 4;
    private const MAX_FRAME_BYTES = 64 * 1024 * 1024;
    private const SELECT_TIMEOUT_SECONDS = 1;
    private const SHUTDOWN_POLL_US = 5_000;
    private const SHUTDOWN_GRACE_POLLS = 20;

    private readonly int $workers;
    private readonly string $autoloadFile;

    /** @var array<int, array{pid: int, socket: resource}> */
    private array $slots = [];

    private bool $started = false;
    private bool $closed = false;

    public function __construct(int $workers = 2, ?string $autoloadFile = null)
    {
        if ($workers < 1) {
            throw new InvalidArgumentException('Worker count must be at least 1.');
        }

        $this->workers = $workers;
        $this->autoloadFile = $autoloadFile ?? dirname(__DIR__) . '/autoload.php';
    }

    public function __destruct()
    {
        $this->shutdown();
    }

    public function capabilities(): array
    {
        return [
            'engine' => 'process',
            'true_threads' => false,
            'zts' => (bool) PHP_ZTS,
            'max_workers' => $this->workers,
        ];
    }

    public function submit(string $taskClass, mixed $payload = null): mixed
    {
        $results = $this->map($taskClass, [0 => $payload]);

        return $results[0];
    }

    public function map(string $taskClass, iterable $payloads): array
    {
        if (!class_exists($taskClass)) {
            throw new InvalidArgumentException("Parallel task class does not exist: {$taskClass}");
        }

        $items = [];
        foreach ($payloads as $key => $payload) {
            $items[] = ['key' => $key, 'payload' => $payload];
        }
        if ($items === []) {
            return [];
        }

        $this->ensureStarted();

        $results = array_fill_keys(array_column($items, 'key'), null);
        $nextIndex = 0;
        $total = count($items);
        /** @var array<int, array{key: int|string, task: string, payload: mixed}> $inflight */
        $inflight = [];
        $freeSlots = array_keys($this->slots);
        $firstError = null;

        while ($nextIndex < $total || $inflight !== []) {
            while ($freeSlots !== [] && $nextIndex < $total && $firstError === null) {
                $slotId = array_shift($freeSlots);
                $item = $items[$nextIndex++];
                $inflight[$slotId] = [
                    'key' => $item['key'],
                    'task' => $taskClass,
                    'payload' => $item['payload'],
                ];

                $sent = $this->writeFrame($this->slots[$slotId]['socket'], [
                    'type' => 'run',
                    'task' => $taskClass,
                    'payload' => $item['payload'],
                ]);
                if (!$sent) {
                    $failed = $inflight[$slotId];
                    unset($inflight[$slotId]);
                    $this->restartSlot($slotId);
                    $freeSlots[] = $slotId;
                    $firstError = new RuntimeException("Parallel worker slot {$slotId} crashed before accepting task {$failed['task']}.");
                }
            }

            if ($inflight === []) {
                break;
            }

            $read = [];
            $socketToSlot = [];
            foreach (array_keys($inflight) as $slotId) {
                $socket = $this->slots[$slotId]['socket'];
                $read[] = $socket;
                $socketToSlot[(int) $socket] = $slotId;
            }

            $write = null;
            $except = null;
            $ready = @stream_select($read, $write, $except, self::SELECT_TIMEOUT_SECONDS);
            if ($ready === false || $ready === 0) {
                continue;
            }

            foreach ($read as $socket) {
                $slotId = $socketToSlot[(int) $socket];
                $job = $inflight[$slotId];
                unset($inflight[$slotId]);

                $frame = $this->readFrame($socket);
                if (!is_array($frame)) {
                    $this->restartSlot($slotId);
                    $freeSlots[] = $slotId;
                    $firstError ??= new RuntimeException("Parallel worker slot {$slotId} exited unexpectedly while running {$job['task']}.");
                    continue;
                }

                $freeSlots[] = $slotId;
                if (($frame['ok'] ?? false) === true) {
                    $results[$job['key']] = $frame['value'] ?? null;
                } else {
                    $message = (string) ($frame['message'] ?? 'Parallel task failed.');
                    $class = (string) ($frame['class'] ?? RuntimeException::class);
                    $code = (int) ($frame['code'] ?? 0);
                    $firstError ??= self::rehydrateException($class, $message, $code);
                }
            }
        }

        if ($firstError !== null) {
            throw $firstError;
        }

        return $results;
    }

    public function shutdown(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;

        foreach ($this->slots as $slot) {
            if (is_resource($slot['socket'])) {
                @$this->writeFrame($slot['socket'], ['type' => 'shutdown']);
                @fclose($slot['socket']);
            }
        }

        if (function_exists('pcntl_waitpid')) {
            foreach ($this->slots as $slot) {
                $status = 0;
                $pid = 0;
                for ($poll = 0; $poll < self::SHUTDOWN_GRACE_POLLS; $poll++) {
                    $pid = pcntl_waitpid($slot['pid'], $status, WNOHANG);
                    if ($pid !== 0) {
                        break;
                    }
                    usleep(self::SHUTDOWN_POLL_US);
                }
                if ($pid === 0 && function_exists('posix_kill')) {
                    @posix_kill($slot['pid'], SIGTERM);
                    pcntl_waitpid($slot['pid'], $status);
                }
            }
        }

        $this->slots = [];
    }

    private function ensureStarted(): void
    {
        if ($this->closed) {
            throw new RuntimeException('ProcessThreadPool has been shut down.');
        }
        if ($this->started) {
            return;
        }

        if (!function_exists('pcntl_fork') || !function_exists('pcntl_waitpid')) {
            throw new RuntimeException('ProcessThreadPool requires ext-pcntl.');
        }
        if (!function_exists('stream_socket_pair')) {
            throw new RuntimeException('ProcessThreadPool requires stream_socket_pair().');
        }

        for ($slotId = 0; $slotId < $this->workers; $slotId++) {
            $this->slots[$slotId] = $this->spawnSlot($slotId);
        }
        $this->started = true;
    }

    /** @return array{pid: int, socket: resource} */
    private function spawnSlot(int $slotId): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if (!is_array($pair) || count($pair) !== 2) {
            throw new RuntimeException("Failed to create IPC socket pair for worker slot {$slotId}.");
        }

        [$parentSocket, $childSocket] = $pair;
        $pid = pcntl_fork();
        if ($pid === -1) {
            fclose($parentSocket);
            fclose($childSocket);
            throw new RuntimeException("pcntl_fork failed while starting worker slot {$slotId}.");
        }

        if ($pid === 0) {
            try {
                if (is_resource($parentSocket)) {
                    fclose($parentSocket);
                }
                // close inherited sibling sockets and mark closed so __destruct() cannot kill siblings
                foreach ($this->slots as $slot) {
                    if (is_resource($slot['socket'])) {
                        @fclose($slot['socket']);
                    }
                }
                $this->slots = [];
                $this->closed = true;
                $this->runWorkerLoop($childSocket);
                if (is_resource($childSocket)) {
                    fclose($childSocket);
                }
                exit(0);
            } catch (Throwable) {
                exit(1);
            }
        }

        fclose($childSocket);

        return ['pid' => $pid, 'socket' => $parentSocket];
    }

    private function restartSlot(int $slotId): void
    {
        if (isset($this->slots[$slotId])) {
            $old = $this->slots[$slotId];
            unset($this->slots[$slotId]);
            if (is_resource($old['socket'])) {
                @fclose($old['socket']);
            }
            if (function_exists('pcntl_waitpid')) {
                $status = 0;
                $reaped = pcntl_waitpid($old['pid'], $status, WNOHANG);
                if ($reaped === 0 && function_exists('posix_kill')) {
                    @posix_kill($old['pid'], SIGKILL);
                    pcntl_waitpid($old['pid'], $status);
                }
            }
        }

        if (!$this->closed) {
            $this->slots[$slotId] = $this->spawnSlot($slotId);
        }
    }

    /** @param resource $socket */
    private function runWorkerLoop($socket): void
    {
        if (is_file($this->autoloadFile)) {
            require_once $this->autoloadFile;
        }

        while (true) {
            $frame = $this->readFrame($socket);
            if (!is_array($frame)) {
                break;
            }
            if (($frame['type'] ?? '') === 'shutdown') {
                break;
            }

            $taskClass = $frame['task'] ?? '';
            $payload = $frame['payload'] ?? null;

            try {
                if (!is_string($taskClass) || !class_exists($taskClass)) {
                    throw new InvalidArgumentException('Parallel task class not found: ' . (string) $taskClass);
                }
                $task = new $taskClass();
                if (!is_callable($task)) {
                    throw new InvalidArgumentException("Parallel task {$taskClass} must define __invoke().");
                }
                $value = $task($payload);
                $this->writeFrame($socket, ['ok' => true, 'value' => $value]);
            } catch (Throwable $error) {
                $this->writeFrame($socket, [
                    'ok' => false,
                    'class' => $error::class,
                    'message' => $error->getMessage(),
                    'code' => (int) $error->getCode(),
                ]);
            }
        }
    }

    /**
     * @param resource $socket
     * @param array<string, mixed> $payload
     */
    private function writeFrame($socket, array $payload): bool
    {
        if (!is_resource($socket)) {
            return false;
        }

        $encoded = serialize($payload);
        $length = strlen($encoded);
        if ($length > self::MAX_FRAME_BYTES) {
            throw new RuntimeException('Parallel IPC frame exceeds maximum allowed size.');
        }

        $packet = pack('N', $length) . $encoded;
        $total = strlen($packet);
        $written = 0;

        while ($written < $total) {
            $bytes = @fwrite($socket, substr($packet, $written));
            if ($bytes === false || $bytes === 0) {
                return false;
            }
            $written += $bytes;
        }

        fflush($socket);

        return true;
    }

    /**
     * @param resource $socket
     * @return array<string, mixed>|null
     */
    private function readFrame($socket): ?array
    {
        $header = $this->readExact($socket, self::HEADER_BYTES);
        if ($header === null) {
            return null;
        }

        $unpacked = unpack('Nlen', $header);
        $length = is_array($unpacked) ? (int) ($unpacked['len'] ?? 0) : 0;
        if ($length <= 0 || $length > self::MAX_FRAME_BYTES) {
            return null;
        }

        $body = $this->readExact($socket, $length);
        if ($body === null) {
            return null;
        }

        $decoded = @unserialize($body, ['allowed_classes' => true]);

        return is_array($decoded) ? $decoded : null;
    }

    /** @param resource $socket */
    private function readExact($socket, int $length): ?string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $remaining = $length - strlen($buffer);
            if ($remaining < 1) {
                break;
            }
            $chunk = @fread($socket, $remaining);
            if ($chunk === false) {
                return null;
            }
            if ($chunk === '') {
                if (feof($socket)) {
                    return null;
                }
                continue;
            }
            $buffer .= $chunk;
        }

        return $buffer;
    }

    private static function rehydrateException(string $class, string $message, int $code): Throwable
    {
        return match ($class) {
            InvalidArgumentException::class => new InvalidArgumentException($message, $code),
            \LogicException::class => new \LogicException($message, $code),
            \DomainException::class => new \DomainException($message, $code),
            default => new RuntimeException($class . ': ' . $message, $code),
        };
    }
}
