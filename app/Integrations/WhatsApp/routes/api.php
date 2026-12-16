<?php

declare(strict_types=1);

use App\Integrations\WhatsApp\Http\Controllers\WhatsAppWebhookController;
use App\Integrations\WhatsApp\Http\Middleware\VerifyWhatsAppWebhookSignature;
use Illuminate\Support\Facades\Route;

Route::get('webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])
    ->middleware('throttle:60,1')->name('webhooks.whatsapp.verify');

Route::post('webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive'])
    ->middleware(VerifyWhatsAppWebhookSignature::class)->name('webhooks.whatsapp.receive');
