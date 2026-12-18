<?php

declare(strict_types=1);

use App\Modules\Materials\Http\Controllers\MaterialsController;
use Illuminate\Support\Facades\Route;

Route::get('quotes/{quote}/materials/pdf', [MaterialsController::class, 'pdfForQuote'])
    ->middleware('auth:sanctum')
    ->whereNumber('quote')
    ->name('quotes.materials.pdf');
