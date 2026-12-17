<?php

declare(strict_types=1);

namespace Stride\Tests;

use Stride\Compiler\CompilationResult;
use Stride\Compiler\Compiler;

function repositoryRoot(): string
{
    return dirname(__DIR__);
}

function skeletonRoot(): string
{
    return repositoryRoot() . '/skeleton';
}

function tempDirectory(string $name): string
{
    $base = sys_get_temp_dir() . '/stride-tests-' . getmypid();
    $directory = $base . '/' . preg_replace('/[^a-z0-9_-]+/i', '-', $name) . '-' . bin2hex(random_bytes(4));
    if (!mkdir($directory, 0777, true) && !is_dir($directory)) {
        fail('cannot create temporary directory ' . $directory);
    }
    Harness::$temporaryDirectories[] = $directory;

    return $directory;
}

/** @param array<string, string> $files */
function writeFiles(string $root, array $files): void
{
    foreach ($files as $path => $contents) {
        $target = $root . '/' . ltrim($path, '/');
        $directory = dirname($target);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            fail('cannot create ' . $directory);
        }
        if (file_put_contents($target, $contents) === false) {
            fail('cannot write ' . $target);
        }
    }
}

/**
 * @param array<string, mixed> $value
 * @return array<string, mixed>
 */
function replacePlaceholder(array $value, string $namespace): array
{
    foreach ($value as $key => $item) {
        if (is_array($item)) {
            $value[$key] = replacePlaceholder($item, $namespace);
            continue;
        }
        if (is_string($item)) {
            $value[$key] = str_replace('{{NS}}', $namespace, $item);
        }
    }

    return $value;
}

/**
 * Every fixture gets its own namespace so classes with the same short name
 * can be compiled in one test process without redeclaration.
 *
 * @param array<string, string> $files
 * @param array<string, mixed> $config
 */
function project(string $name, array $files, array $config = []): string
{
    static $counter = 0;
    $namespace = 'App\\Fx' . (++$counter) . '\\';
    $namespace = rtrim($namespace, '\\');

    $root = tempDirectory($name);
    foreach ($files as $path => $contents) {
        $files[$path] = str_replace('{{NS}}', $namespace, $contents);
    }
    $config = replacePlaceholder($config, $namespace);
    $config += [
        'app_module' => $namespace . '\\AppModule',
        'namespace' => $namespace . '\\',
        'paths' => ['app'],
        'debug' => false,
    ];

    $files += [
        'composer.json' => json_encode([
            'name' => 'stride/test-fixture',
            'autoload' => ['psr-4' => [$namespace . '\\' => 'app/']],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        'config/app.php' => "<?php\n\ndeclare(strict_types=1);\n\nreturn " . var_export($config, true) . ";\n",
    ];
    writeFiles($root, $files);

    return $root;
}

/** @param array<string, mixed>|null $config */
function compileProject(string $root, ?array $config = null): CompilationResult
{
    $config ??= require $root . '/config/app.php';

    return (new Compiler($root, $config))->compile();
}

/**
 * @param array<string, string> $files
 * @param array<string, mixed> $config
 * @return array{string, CompilationResult}
 */
function buildProject(string $name, array $files, array $config = []): array
{
    $root = project($name, $files, $config);
    $result = compileProject($root);
    if (!$result->ok()) {
        fail('fixture failed to compile: ' . diagnosticText($result));
    }
    writeFiles($root, [
        'var/cache/stride/app.php' => $result->appFile,
        'var/cache/stride/routes.json' => $result->routesJson,
        'var/cache/stride/manifest.php' => $result->manifestFile,
        'var/cache/stride/preload.php' => $result->preloadFile,
    ]);

    return [$root, $result];
}

function buildSkeleton(): string
{
    static $root = null;
    if ($root !== null) {
        return $root;
    }

    $root = tempDirectory('skeleton');
    copyTree(skeletonRoot(), $root);
    $result = compileProject($root);
    if (!$result->ok()) {
        fail('skeleton failed to compile: ' . diagnosticText($result));
    }
    writeFiles($root, [
        'var/cache/stride/app.php' => $result->appFile,
        'var/cache/stride/routes.json' => $result->routesJson,
        'var/cache/stride/manifest.php' => $result->manifestFile,
        'var/cache/stride/preload.php' => $result->preloadFile,
    ]);

    return $root;
}

function copyTree(string $source, string $destination): void
{
    $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::SELF_FIRST,
    );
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
}

function removeTree(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }
    $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $item) {
        // isDir() follows links, so check the link itself before deciding.
        !$item->isLink() && $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($directory);
}

function diagnosticText(CompilationResult $result): string
{
    $lines = [];
    foreach ($result->diagnostics->all() as $diagnostic) {
        $lines[] = $diagnostic->format();
    }

    return implode("\n", $lines);
}

function assertDiagnostic(CompilationResult $result, string $needle): void
{
    Harness::$assertions++;
    foreach ($result->diagnostics->all() as $diagnostic) {
        if (str_contains($diagnostic->message, $needle) || ($diagnostic->hint !== null && str_contains($diagnostic->hint, $needle))) {
            return;
        }
    }

    fail('no diagnostic containing ' . export($needle) . "\n" . diagnosticText($result));
}

function assertNoDiagnostics(CompilationResult $result): void
{
    Harness::$assertions++;
    if ($result->diagnostics->all() !== []) {
        fail('expected no diagnostics, got: ' . diagnosticText($result));
    }
}

/**
 * @param list<string> $command
 * @return array{code: int, stdout: string, stderr: string}
 */
function runCommand(array $command, ?string $cwd = null): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $process = proc_open($command, $descriptors, $pipes, $cwd);
    if (!is_resource($process)) {
        fail('cannot start command ' . implode(' ', $command));
    }
    fclose($pipes[0]);
    $stdout = (string) stream_get_contents($pipes[1]);
    $stderr = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);

    return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
}

function lintFile(string $file): string
{
    $result = runCommand([PHP_BINARY, '-l', $file]);
    if ($result['code'] !== 0) {
        fail('generated file does not lint: ' . $result['stdout'] . $result['stderr']);
    }

    return $result['stdout'];
}

/** @return list<string> */
function reflectionWords(string $file): array
{
    $source = (string) file_get_contents($file);
    $tokens = token_get_all($source);
    $found = [];
    foreach ($tokens as $token) {
        if (!is_array($token) || !in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            continue;
        }
        if (str_contains(strtolower($token[1]), 'reflection')) {
            $found[] = $token[1];
        }
    }

    return $found;
}
