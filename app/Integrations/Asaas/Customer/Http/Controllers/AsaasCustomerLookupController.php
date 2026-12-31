<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Customer\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Http\Resources\AsaasCustomerLookupResource;
use App\Integrations\Asaas\Customer\Services\AsaasCustomerLookupService;
use App\Modules\Clients\Models\Client;
use Illuminate\Http\JsonResponse;

class AsaasCustomerLookupController extends Controller
{
    public function __invoke(AsaasAccount $asaasAccount, Client $client, AsaasCustomerLookupService $service): JsonResponse
    {
        return AsaasCustomerLookupResource::make($service->lookup($asaasAccount, $client))
            ->additional(['message' => __('asaas.customer_consulted')])->response()
            ->header('Cache-Control', 'no-store, private');
    }
}
