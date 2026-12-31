<?php

declare(strict_types=1);

use App\Modules\Materials\Http\Controllers\MaterialsController;
use App\Modules\Materials\Http\Controllers\MaterialSuggestionController;
use Illuminate\Support\Facades\Route;

Route::get('materials/suggestions', [MaterialSuggestionController::class, 'index'])
    ->middleware('auth:sanctum')
    ->name('materials.suggestions.index');

Route::get('materials/suggestions/{code}', [MaterialSuggestionController::class, 'show'])
    ->middleware('auth:sanctum')
    ->name('materials.suggestions.show');

Route::get('materials/units', [MaterialSuggestionController::class, 'units'])
    ->middleware('auth:sanctum')
    ->name('materials.units.index');

Route::get('quotes/{quote}/materials/pdf', [MaterialsController::class, 'pdfForQuote'])
    ->middleware('auth:sanctum')
    ->can('view', 'quote')
    ->whereNumber('quote')
    ->name('quotes.materials.pdf');

Route::get('quotes/{quote}/materials/shared-pdf', [MaterialsController::class, 'sharedPdf'])
    ->middleware(['signed', 'throttle:60,1', 'cache.headers:private;no_store'])
    ->whereNumber('quote')->name('quotes.materials.shared-pdf');

Route::middleware(['auth:sanctum', 'can:update,quote'])->scopeBindings()->group(function (): void {
    Route::apiResource('quotes.materials', MaterialsController::class)
        ->where(['quote' => '[0-9]+', 'material' => '[0-9]+']);
});
