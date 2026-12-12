<?php

declare(strict_types=1);

use App\Modules\Clients\Http\Controllers\ClientController;
use Illuminate\Support\Facades\Route;

Route::get('clients', [ClientController::class, 'index'])
    ->middleware('auth:sanctum')
    ->name('clients.index');

Route::post('clients', [ClientController::class, 'store'])
    ->middleware('auth:sanctum')
    ->name('clients.store');

Route::get('clients/{id}', [ClientController::class, 'show'])
    ->middleware('auth:sanctum')
    ->whereNumber('id')
    ->name('clients.show');

Route::patch('clients/{id}', [ClientController::class, 'update'])
    ->middleware('auth:sanctum')
    ->whereNumber('id')
    ->name('clients.update');

Route::delete('clients/{id}', [ClientController::class, 'destroy'])
    ->middleware('auth:sanctum')
    ->whereNumber('id')
    ->name('clients.destroy');
