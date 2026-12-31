<?php

namespace App\Integrations\Asaas\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Integrations\Asaas\Http\Requests\StoreAsaasPaymentRequest;
use App\Integrations\Asaas\Http\Resources\AsaasPaymentResource;
use App\Integrations\Asaas\Http\Resources\AsaasPixQrCodeResource;
use App\Integrations\Asaas\Models\AsaasAccount;
use App\Integrations\Asaas\Models\AsaasPayment;
use App\Integrations\Asaas\Services\AsaasPaymentQueryService;
use App\Integrations\Asaas\Services\AsaasPaymentRecoveryService;
use App\Integrations\Asaas\Services\AsaasPaymentService;
use App\Modules\Clients\Models\Client;
use Illuminate\Http\JsonResponse;

class AsaasPaymentController extends Controller
{
    public function __construct(private readonly AsaasPaymentQueryService $query) {}

    public function store(StoreAsaasPaymentRequest $request, AsaasAccount $asaasAccount, Client $client, AsaasPaymentService $service): JsonResponse
    {
        $customer = $this->query->customerFor($asaasAccount, $client);
        $payment = $service->create($asaasAccount, $customer, $request->validated());

        return AsaasPaymentResource::make($payment)
            ->additional(['message' => __('asaas.payment_created')])->response()
            ->header('Cache-Control', 'no-store, private');
    }

    public function show(AsaasAccount $asaasAccount, AsaasPayment $asaasPayment): JsonResponse
    {
        return AsaasPaymentResource::make($this->query->find($asaasAccount, $asaasPayment))
            ->additional(['message' => __('asaas.payment_consulted')])->response()
            ->header('Cache-Control', 'no-store, private');
    }

    public function recover(AsaasAccount $asaasAccount, AsaasPayment $asaasPayment, AsaasPaymentRecoveryService $service): JsonResponse
    {
        return AsaasPaymentResource::make($service->recover($asaasAccount, $asaasPayment))
            ->additional(['message' => __('asaas.payment_recovered')])->response()
            ->header('Cache-Control', 'no-store, private');
    }

    public function pixQrCode(AsaasAccount $asaasAccount, AsaasPayment $asaasPayment): JsonResponse
    {
        return AsaasPixQrCodeResource::make($this->query->pixQrCode($asaasAccount, $asaasPayment))
            ->additional(['message' => __('asaas.payment_qr_consulted')])->response()
            ->header('Cache-Control', 'no-store, private');
    }
}
