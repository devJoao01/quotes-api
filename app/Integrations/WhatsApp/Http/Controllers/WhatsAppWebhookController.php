<?php

declare(strict_types=1);

namespace App\Integrations\WhatsApp\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Integrations\WhatsApp\Http\Requests\ReceiveWhatsAppWebhookRequest;
use App\Integrations\WhatsApp\Http\Requests\VerifyWhatsAppWebhookRequest;
use App\Integrations\WhatsApp\Services\WhatsAppWebhookService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class WhatsAppWebhookController extends Controller
{
    public function __construct(private readonly WhatsAppWebhookService $webhookService) {}

    public function verify(VerifyWhatsAppWebhookRequest $request): Response
    {
        return response($this->webhookService->verify($request->validated()), 200)
            ->header('Content-Type', 'text/plain; charset=UTF-8');
    }

    public function receive(ReceiveWhatsAppWebhookRequest $request): JsonResponse
    {
        $this->webhookService->receive($request->validated());

        return response()->json(['received' => true]);
    }
}
