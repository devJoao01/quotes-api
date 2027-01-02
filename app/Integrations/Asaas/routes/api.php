<?php

declare(strict_types=1);

use App\Integrations\Asaas\Account\Http\Controllers\AsaasAccountController;
use App\Integrations\Asaas\Customer\Http\Controllers\AsaasCustomerController;
use App\Integrations\Asaas\Customer\Http\Controllers\AsaasCustomerLookupController;
use App\Integrations\Asaas\Payment\Http\Controllers\AsaasPaymentController;
use App\Integrations\Asaas\Webhook\Http\Controllers\AsaasWebhookController;
use Illuminate\Support\Facades\Route;

Route::post('webhooks/asaas/{asaasAccount}', [AsaasWebhookController::class, 'receive'])
    ->whereNumber('asaasAccount')->middleware('throttle:300,1')->name('asaas.webhook.receive');

Route::middleware('auth:sanctum')->prefix('integrations/asaas')->name('asaas.')->group(function (): void {
    Route::post('accounts/{asaasAccount}/webhook-token', [AsaasWebhookController::class, 'rotateToken'])
        ->whereNumber('asaasAccount')->middleware('throttle:10,1')->name('webhook.token');
    Route::post('accounts/{asaasAccount}/clients/{client}/payments', [AsaasPaymentController::class, 'store'])
        ->whereNumber(['asaasAccount', 'client'])->middleware('throttle:10,1')->name('payments.store');
    Route::get('accounts/{asaasAccount}/payments/{asaasPayment}', [AsaasPaymentController::class, 'show'])
        ->whereNumber(['asaasAccount', 'asaasPayment'])->middleware('throttle:30,1')->name('payments.show');
    Route::post('accounts/{asaasAccount}/payments/{asaasPayment}/recover', [AsaasPaymentController::class, 'recover'])
        ->whereNumber(['asaasAccount', 'asaasPayment'])->middleware('throttle:10,1')->name('payments.recover');
    Route::get('accounts/{asaasAccount}/payments/{asaasPayment}/pix-qr-code', [AsaasPaymentController::class, 'pixQrCode'])
        ->whereNumber(['asaasAccount', 'asaasPayment'])->middleware('throttle:30,1')->name('payments.pix-qr-code');
    Route::get('accounts', [AsaasAccountController::class, 'index'])->name('accounts.index');
    Route::get('accounts/{asaasAccount}/clients/{client}/customer', AsaasCustomerLookupController::class)
        ->whereNumber(['asaasAccount', 'client'])->middleware('throttle:30,1')->name('customers.lookup');
    Route::post('accounts/{asaasAccount}/clients/{client}/customer', AsaasCustomerController::class)
        ->whereNumber(['asaasAccount', 'client'])->middleware('throttle:10,1')->name('customers.connect');
    Route::post('accounts', [AsaasAccountController::class, 'store'])->middleware('throttle:10,1')->name('accounts.store');
    Route::delete('accounts/{asaasAccount}', [AsaasAccountController::class, 'destroy'])
        ->whereNumber('asaasAccount')->name('accounts.destroy');
});
