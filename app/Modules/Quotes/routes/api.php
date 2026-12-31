<?php

declare(strict_types=1);

use App\Modules\Quotes\Http\Controllers\ClientQuoteController;
use App\Modules\Quotes\Http\Controllers\QuoteController;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Support\Facades\Route;

Route::get('clients/{client}/quotes', [ClientQuoteController::class, 'index'])
    ->middleware('auth:sanctum')
    ->can('view', 'client')
    ->whereNumber('client')
    ->name('clients.quotes.index');

Route::get('quotes', [QuoteController::class, 'index'])
    ->middleware('auth:sanctum')
    ->can('viewAny', Quote::class)
    ->name('quotes.index');

Route::post('quotes', [QuoteController::class, 'store'])
    ->middleware('auth:sanctum')
    ->can('create', Quote::class)
    ->name('quotes.store');

Route::get('quotes/{quote}', [QuoteController::class, 'show'])
    ->middleware('auth:sanctum')
    ->can('view', 'quote')
    ->whereNumber('quote')
    ->name('quotes.show');

Route::patch('quotes/{quote}', [QuoteController::class, 'update'])
    ->middleware('auth:sanctum')
    ->can('update', 'quote')
    ->whereNumber('quote')
    ->name('quotes.update');

Route::delete('quotes/{quote}', [QuoteController::class, 'destroy'])
    ->middleware('auth:sanctum')
    ->can('delete', 'quote')
    ->whereNumber('quote')
    ->name('quotes.destroy');

Route::get('quotes/{quote}/pdf', [QuoteController::class, 'pdf'])
    ->middleware('auth:sanctum')
    ->can('view', 'quote')
    ->whereNumber('quote')
    ->name('quotes.pdf');

Route::post('quotes/{quote}/send', [QuoteController::class, 'send'])
    ->can('send', 'quote')
    ->middleware('auth:sanctum')->whereNumber('quote')->name('quotes.send');

Route::get('quotes/{quote}/shared-pdf', [QuoteController::class, 'sharedPdf'])
    ->middleware(['signed', 'throttle:60,1', 'cache.headers:private;no_store'])
    ->whereNumber('quote')->name('quotes.shared-pdf');

Route::get('quotes/{quote}/approval', [QuoteController::class, 'approval'])
    ->middleware(['signed', 'throttle:60,1'])->whereNumber('quote')->name('quotes.approval');

Route::post('quotes/{quote}/approval', [QuoteController::class, 'decide'])
    ->middleware(['signed', 'throttle:60,1'])->whereNumber('quote')->name('quotes.decision');
