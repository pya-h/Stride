<?php

declare(strict_types=1);

use App\Http\Controllers\BenchController;
use Illuminate\Support\Facades\Route;

Route::get('/health', [BenchController::class, 'health']);
Route::get('/users/{id}', [BenchController::class, 'show'])->whereNumber('id');
Route::post('/users', [BenchController::class, 'create']);
Route::get('/middleware', [BenchController::class, 'middleware'])->middleware('bench.route');
Route::get('/db/user/{id}', [BenchController::class, 'dbShow'])->whereNumber('id');
Route::get('/db/users', [BenchController::class, 'dbIndex']);
Route::post('/db/users', [BenchController::class, 'dbCreate']);
