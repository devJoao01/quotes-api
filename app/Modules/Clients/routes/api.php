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
