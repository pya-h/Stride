<?php

declare(strict_types=1);

$exampleRoot = dirname(__DIR__);
$generatedRoot = $exampleRoot . '/generated/http-client';

foreach (glob($generatedRoot . '/*.php') ?: [] as $file) {
    if (basename($file) !== 'ApiClient.php') {
        require_once $file;
    }
}
foreach (glob($generatedRoot . '/Dtos/*.php') ?: [] as $file) {
    require_once $file;
}
require_once $generatedRoot . '/ApiClient.php';

use Example\HttpClient\Remote\ApiClient;

$baseUrl = getenv('STRIDE_HTTP_CLIENT_BASE_URL') ?: 'http://127.0.0.1:8080';
$client = new ApiClient($baseUrl, static function (string $method, string $uri, array $headers, mixed $body): array {
    $headers['Authorization'] = 'Bearer example-service-token';
    $headers['Accept'] = 'application/json';
    if ($body !== null) {
        $headers['Content-Type'] = 'application/json';
    }

    $streamHeaders = [];
    foreach ($headers as $name => $value) {
        $streamHeaders[] = $name . ': ' . $value;
    }

    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $streamHeaders),
            'content' => $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR),
            'ignore_errors' => true,
            'timeout' => 5,
        ],
    ]);
    $responseBody = file_get_contents($uri, false, $context);
    if ($responseBody === false) {
        throw new RuntimeException('PHP service request failed');
    }

    $status = 0;
    foreach ($http_response_header ?? [] as $header) {
        if (preg_match('/^HTTP\/\S+\s+(\d+)/', $header, $match)) {
            $status = (int) $match[1];
        }
    }

    return [
        'status' => $status,
        'headers' => [],
        'body' => json_decode($responseBody, true, 512, JSON_THROW_ON_ERROR),
    ];
});

$users = $client->listUsers();
echo json_encode($users, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
