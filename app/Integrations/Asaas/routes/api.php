<?php

declare(strict_types=1);

use App\Integrations\Asaas\Http\Controllers\AsaasAccountController;
use App\Integrations\Asaas\Http\Controllers\AsaasCustomerController;
use App\Integrations\Asaas\Http\Controllers\AsaasCustomerLookupController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->prefix('integrations/asaas')->name('asaas.')->group(function (): void {
    Route::get('accounts', [AsaasAccountController::class, 'index'])->name('accounts.index');
    Route::get('accounts/{asaasAccount}/clients/{client}/customer', AsaasCustomerLookupController::class)
        ->whereNumber(['asaasAccount', 'client'])->middleware('throttle:30,1')->name('customers.lookup');
    Route::post('accounts/{asaasAccount}/clients/{client}/customer', AsaasCustomerController::class)
        ->whereNumber(['asaasAccount', 'client'])->middleware('throttle:10,1')->name('customers.connect');
    Route::post('accounts', [AsaasAccountController::class, 'store'])->middleware('throttle:10,1')->name('accounts.store');
    Route::delete('accounts/{asaasAccount}', [AsaasAccountController::class, 'destroy'])
        ->whereNumber('asaasAccount')->name('accounts.destroy');
});
