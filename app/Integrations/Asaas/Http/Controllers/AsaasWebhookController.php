<?php

namespace App\Integrations\Asaas\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Integrations\Asaas\Http\Requests\ReceiveAsaasWebhookRequest;
use App\Integrations\Asaas\Models\AsaasAccount;
use App\Integrations\Asaas\Services\AsaasWebhookService;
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
