<?php

declare(strict_types=1);

namespace Stride\HttpClient;

use Stride\Cli\CommandProvider;
use Stride\HttpClient\Codegen\HttpClientGenerator;

final class HttpClientCommandProvider implements CommandProvider
{
    /** @return list<array{name: string, description: string}> */
    public function commands(): array
    {
        return [[
            'name' => 'http-client:generate',
            'description' => 'Generate a typed PHP client from an OpenAPI 3.1 document',
        ]];
    }

    public function handle(string $command, string $root, array $config, array $options): int
    {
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

        $document = json_decode((string) file_get_contents($openApi), true);
        if (!is_array($document) || ($document['openapi'] ?? null) !== '3.1.0') {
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
            $out = 'generated/http-client';
        }
        $out = str_starts_with($out, '/') ? $out : $root . '/' . $out;

        $generator = new HttpClientGenerator();
        $files = $generator->generate($document, $namespace);
        foreach ($files as $relative => $source) {
            $path = rtrim($out, '/') . '/' . $relative;
            if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0777, true) && !is_dir(dirname($path))) {
                fwrite(STDERR, 'error: cannot create ' . dirname($path) . "\n");

                return 1;
            }
            if (file_put_contents($path, $source) === false) {
                fwrite(STDERR, "error: cannot write {$path}\n");

                return 1;
            }
        }

        echo 'generated ' . count($files) . " HTTP client files in {$out}\n";

        return 0;
    }
}
