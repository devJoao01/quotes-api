<?php

declare(strict_types=1);

use App\Modules\Clients\Http\Controllers\ClientController;
use Illuminate\Support\Facades\Route;

Route::post('clients', [ClientController::class, 'store'])
    ->middleware('auth:sanctum')
    ->name('clients.store');
