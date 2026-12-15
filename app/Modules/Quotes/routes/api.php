<?php

declare(strict_types=1);

use App\Modules\Quotes\Http\Controllers\QuoteController;
use Illuminate\Support\Facades\Route;

Route::get('quotes', [QuoteController::class, 'index'])
    ->middleware('auth:sanctum')
    ->name('quotes.index');

Route::post('quotes', [QuoteController::class, 'store'])
    ->middleware('auth:sanctum')
    ->name('quotes.store');
