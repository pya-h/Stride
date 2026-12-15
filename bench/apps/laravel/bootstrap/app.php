<?php

declare(strict_types=1);

use App\Http\Middleware\BenchMiddlewareFour;
use App\Http\Middleware\BenchMiddlewareOne;
use App\Http\Middleware\BenchMiddlewareThree;
use App\Http\Middleware\BenchMiddlewareTwo;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(using: function (): void {
        require __DIR__ . '/../routes/web.php';
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append([
            BenchMiddlewareOne::class,
            BenchMiddlewareTwo::class,
            BenchMiddlewareThree::class,
        ]);
        $middleware->alias(['bench.route' => BenchMiddlewareFour::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
