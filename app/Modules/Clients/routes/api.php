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

Route::get('clients/{client}', [ClientController::class, 'show'])
    ->middleware('auth:sanctum')
    ->whereNumber('client')
    ->name('clients.show');

Route::get('clients/{client}/quotes', [ClientController::class, 'quotes'])
    ->middleware('auth:sanctum')
    ->whereNumber('client')
    ->name('clients.quotes.index');

Route::patch('clients/{client}', [ClientController::class, 'update'])
    ->middleware('auth:sanctum')
    ->whereNumber('client')
    ->name('clients.update');

Route::delete('clients/{client}', [ClientController::class, 'destroy'])
    ->middleware('auth:sanctum')
    ->whereNumber('client')
    ->name('clients.destroy');
