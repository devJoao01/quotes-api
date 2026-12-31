<?php

namespace App\Integrations\Asaas\Webhook\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Webhook\Http\Requests\ReceiveAsaasWebhookRequest;
use App\Integrations\Asaas\Webhook\Services\AsaasWebhookService;
use Illuminate\Http\JsonResponse;

class AsaasWebhookController extends Controller
{
    public function rotateToken(AsaasAccount $asaasAccount, AsaasWebhookService $service): JsonResponse
    {
        return response()->json(['data' => [
            'token' => $service->rotateToken($asaasAccount),
            'webhook_path' => route('asaas.webhook.receive', ['asaasAccount' => $asaasAccount], false),
            'events' => AsaasWebhookService::EVENTS,
        ]])->header('Cache-Control', 'no-store, private');
    }

    public function receive(ReceiveAsaasWebhookRequest $request, AsaasAccount $asaasAccount, AsaasWebhookService $service): JsonResponse
    {
        $service->receive($asaasAccount, $request->validated());

        return response()->json(['received' => true])->header('Cache-Control', 'no-store, private');
    }
}
