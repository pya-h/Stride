<?php

declare(strict_types=1);

namespace Stride\HttpClient;

use Stride\Cli\CommandProvider;
use Stride\HttpClient\Codegen\HttpClientGenerator;
use Stride\HttpClient\Codegen\TypeScriptHttpClientGenerator;

final class HttpClientCommandProvider implements CommandProvider
{
    /** @return list<array{name: string, description: string}> */
    public function commands(): array
    {
        return [[
            'name' => 'http-client:generate',
            'description' => 'Generate a typed PHP or TypeScript client from an OpenAPI 3.1 document',
        ]];
    }

    public function handle(string $command, string $root, array $config, array $options): int
    {
        $target = $options['target'] ?? 'php';
        if (!is_string($target) || !in_array($target, ['php', 'ts'], true)) {
            fwrite(STDERR, "error: --target must be php or ts\n");

            return 2;
        }
        $mode = $options['mode'] ?? null;
        if ($target === 'php' && $mode !== null) {
            fwrite(STDERR, "error: --mode is valid only with --target ts\n");

            return 2;
        }
        if ($target === 'ts') {
            if ($mode === null) {
                $mode = 'fetch';
            } elseif (!is_string($mode) || !in_array($mode, ['fetch', 'axios'], true)) {
                fwrite(STDERR, "error: --mode must be fetch or axios\n");

                return 2;
            }
        }

        $openApi = $options['openapi'] ?? null;
        if (!is_string($openApi) || $openApi === '') {
            $openApi = $root . '/openapi.json';
        } elseif (!str_starts_with($openApi, '/') && !preg_match('/^[A-Za-z]:[\\\\\/]/', $openApi)) {
            $openApi = $root . '/' . $openApi;
        }
        if (!is_file($openApi)) {
            fwrite(STDERR, "error: OpenAPI document not found: {$openApi}\n");

            return 1;
        }

        $raw = @file_get_contents($openApi);
        if ($raw === false) {
            fwrite(STDERR, "error: cannot read OpenAPI document: {$openApi}\n");

            return 1;
        }
        $document = json_decode($raw, true);
        if (!is_array($document)) {
            fwrite(STDERR, "error: {$openApi} is not valid JSON\n");

            return 1;
        }
        $version = $document['openapi'] ?? null;
        if (!is_string($version) || preg_match('/^3\.1(?:\.\d+)?$/', $version) !== 1) {
            fwrite(STDERR, "error: {$openApi} is not an OpenAPI 3.1 document\n");

            return 1;
        }

        $namespace = $options['namespace'] ?? null;
        if (!is_string($namespace) || $namespace === '') {
            $namespace = 'App\\HttpClients';
        }
        $namespace = trim($namespace, '\\');
        $out = $options['output'] ?? null;
        if (!is_string($out) || $out === '') {
            $out = $target === 'ts' ? 'generated/http-client-ts' : 'generated/http-client';
        }
        if (!str_starts_with($out, '/') && !preg_match('/^[A-Za-z]:[\\\\\/]/', $out)) {
            $out = $root . '/' . $out;
        }

        try {
            $files = $target === 'ts'
                ? (new TypeScriptHttpClientGenerator())->generate($document, $mode)
                : (new HttpClientGenerator())->generate($document, $namespace);
        } catch (\InvalidArgumentException $exception) {
            fwrite(STDERR, 'error: ' . $exception->getMessage() . "\n");

            return 1;
        }
        foreach ($files as $relative => $source) {
            $path = rtrim($out, '/') . '/' . $relative;
            if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0777, true) && !is_dir(dirname($path))) {
                fwrite(STDERR, 'error: cannot create ' . dirname($path) . "\n");

                return 1;
            }
            if (@file_put_contents($path, $source) === false) {
                fwrite(STDERR, "error: cannot write {$path}\n");

                return 1;
            }
        }

        echo 'generated ' . count($files) . " HTTP client files in {$out}\n";

        return 0;
    }
}
