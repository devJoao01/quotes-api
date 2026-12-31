<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Customer\Services;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Services\AsaasClientFactory;
use App\Modules\Clients\Models\Client;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use LogicException;

class AsaasCustomerLookupService
{
    public function __construct(private readonly AsaasClientFactory $factory) {}

    /** @return array{client_id: int, asaas_account_id: int, status: string, customer: array|null} */
    public function lookup(AsaasAccount $account, Client $client): array
    {
        Gate::authorize('view', $account);
        Gate::authorize('view', $client);

        $document = Validator::make(['document' => $client->document], [
            'document' => ['required', 'string', 'regex:/^(?:[0-9]{11}|[0-9]{14})$/D'],
        ])->validate()['document'];

        try {
            $result = $this->factory->customer($account)->findByDocument($document);
        } catch (LogicException) {
            throw ValidationException::withMessages(['asaas_account' => __('asaas.connection_changed')]);
        }

        return [
            'client_id' => $client->getKey(),
            'asaas_account_id' => $account->getKey(),
            ...$result,
        ];
    }
}
