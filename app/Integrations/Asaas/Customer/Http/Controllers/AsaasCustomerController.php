<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Customer\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Http\Resources\AsaasCustomerResource;
use App\Integrations\Asaas\Customer\Services\AsaasCustomerService;
use App\Modules\Clients\Models\Client;
use Illuminate\Http\JsonResponse;

class AsaasCustomerController extends Controller
{
    public function __invoke(AsaasAccount $asaasAccount, Client $client, AsaasCustomerService $service): JsonResponse
    {
        return AsaasCustomerResource::make($service->connect($asaasAccount, $client))
            ->additional(['message' => __('asaas.customer_connected')])->response()
            ->header('Cache-Control', 'no-store, private');
    }
}
