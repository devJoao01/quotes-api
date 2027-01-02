<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Customer\Services;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Contracts\CustomerGatewayContract;
use App\Integrations\Asaas\Customer\Models\AsaasCustomer;
use App\Integrations\Asaas\Exceptions\AsaasConnectionChangedException;
use App\Integrations\Asaas\Exceptions\AsaasRequestException;
use App\Integrations\Asaas\Services\AsaasClientFactory;
use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

class AsaasCustomerService
{
    public function __construct(private readonly AsaasClientFactory $factory) {}

    public function connect(AsaasAccount $account, Client $client): AsaasCustomer
    {
        Gate::authorize('view', $account);
        Gate::authorize('view', $client);

        [$account, $client, $link] = $this->reserve($account, $client);
        $created = $link->wasRecentlyCreated;

        try {
            $gateway = $this->factory->customer($account);
            $customer = $this->resolveCustomer($gateway, $account, $client, $link);

            $result = $this->finish($account, $client, $link, $customer);
            $result->wasRecentlyCreated = $created;

            return $result;
        } catch (LogicException) {
            throw ValidationException::withMessages(['asaas_account' => __('asaas.connection_changed')]);
        }
    }

    /** @return array{external_id: string, name: string, document: string, email: string|null, phone: string|null, external_reference: string|null, deleted: bool} */
    private function resolveCustomer(CustomerGatewayContract $gateway, AsaasAccount $account, Client $client, AsaasCustomer $link): array
    {
        if ($link->external_id !== null) {
            $customer = $gateway->find($link->external_id);
            if ($customer === null) {
                $this->conflict('customer_missing');
            }

            return $customer;
        }

        $lookup = $gateway->findByDocument($link->document);
        if ($lookup['status'] === 'ambiguous') {
            $this->conflict('customer_ambiguous');
        }
        $customer = $lookup['customer'];
        if ($customer !== null) {
            return $customer;
        }

        $payload = $this->claimCreation($account, $client, $link);
        try {
            return $gateway->create($payload);
        } catch (AsaasConnectionChangedException $exception) {
            AsaasCustomer::query()->whereKey($link->getKey())
                ->where('status', 'creating')->whereNull('external_id')
                ->update(['status' => 'pending']);
            throw $exception;
        } catch (AsaasRequestException $exception) {
            AsaasCustomer::query()->whereKey($link->getKey())
                ->where('status', 'creating')->whereNull('external_id')
                ->update(['status' => $exception->outcomeUnknown ? 'uncertain' : 'pending']);
            throw $exception;
        }
    }

    /** @return array{AsaasAccount, Client, AsaasCustomer} */
    private function reserve(AsaasAccount $account, Client $client): array
    {
        try {
            return DB::transaction(function () use ($account, $client): array {
                [$account, $client] = $this->lockedContext($account, $client);
                $document = Validator::make(['document' => $client->document], [
                    'document' => ['required', 'string', 'regex:/^(?:[0-9]{11}|[0-9]{14})$/D'],
                ])->validate()['document'];
                $link = $account->customers()->whereBelongsTo($client)->first() ?? $account->customers()->make();
                if ($link->exists && $link->document !== $document) {
                    $this->conflict('customer_document_changed');
                }
                if (! $link->exists) {
                    $link->client()->associate($client);
                    $link->fill([
                        'document' => $document,
                        'external_reference' => (string) Str::uuid(),
                        'status' => 'pending',
                    ])->save();
                }

                return [$account, $client, $link];
            });
        } catch (UniqueConstraintViolationException) {
            $this->conflict('customer_conflict');
        }
    }

    /** @return array{name: string, document: string, external_reference: string, notification_disabled: bool, email?: string|null, phone?: string|null} */
    private function claimCreation(AsaasAccount $account, Client $client, AsaasCustomer $link): array
    {
        return DB::transaction(function () use ($account, $client, $link): array {
            [, $currentClient] = $this->lockedContext($account, $client, $link);
            $current = AsaasCustomer::query()->whereKey($link->getKey())->lockForUpdate()->firstOrFail();
            if ($current->status !== 'pending' || $current->external_id !== null) {
                $this->conflict('customer_uncertain');
            }

            $data = Validator::make(Arr::only($currentClient->getAttributes(), ['name', 'document', 'email', 'phone']), [
                'name' => ['required', 'string', 'max:255'],
                'document' => ['required', 'string', 'regex:/^(?:[0-9]{11}|[0-9]{14})$/D'],
                'email' => ['nullable', 'string', 'email:rfc', 'max:255'],
                'phone' => ['nullable', 'string', 'regex:/^[0-9]{10,11}$/D'],
            ])->validate();

            $current->update(['status' => 'creating', 'creation_started_at' => now()]);

            return [...$data, 'external_reference' => $current->external_reference, 'notification_disabled' => true];
        });
    }

    /** @param array{external_id: string, document: string, deleted: bool, external_reference: string|null} $customer */
    private function finish(AsaasAccount $account, Client $client, AsaasCustomer $link, array $customer): AsaasCustomer
    {
        try {
            return DB::transaction(function () use ($account, $client, $link, $customer): AsaasCustomer {
                $this->lockedContext($account, $client, $link);
                $current = AsaasCustomer::query()->whereKey($link->getKey())->lockForUpdate()->firstOrFail();
                if ($customer['deleted'] || $customer['document'] !== $current->document
                    || ($current->external_id !== null && $current->external_id !== $customer['external_id'])) {
                    $this->conflict('customer_conflict');
                }
                if (in_array($current->status, ['creating', 'uncertain'], true)
                    && $customer['external_reference'] !== $current->external_reference) {
                    $this->conflict('customer_uncertain');
                }

                if ($current->status !== 'linked') {
                    $current->update([
                        'external_id' => $customer['external_id'],
                        'status' => 'linked',
                        'linked_at' => now(),
                    ]);
                }

                return $current;
            });
        } catch (UniqueConstraintViolationException) {
            $this->conflict('customer_conflict');
        }
    }

    /** @return array{AsaasAccount, Client} */
    private function lockedContext(AsaasAccount $account, Client $client, ?AsaasCustomer $link = null): array
    {
        User::query()->whereKey($account->user_id)->lockForUpdate()->firstOrFail();
        $currentAccount = AsaasAccount::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
        $currentClient = Client::query()->whereKey($client->getKey())->lockForUpdate()->firstOrFail();
        Gate::authorize('view', $currentAccount);
        Gate::authorize('view', $currentClient);

        if ($currentAccount->disconnected_at !== null || blank($currentAccount->api_key)
            || $currentAccount->connection_version !== $account->connection_version) {
            throw ValidationException::withMessages(['asaas_account' => __('asaas.connection_changed')]);
        }
        if ($link !== null && $currentClient->document !== $link->document) {
            $this->conflict('customer_document_changed');
        }

        return [$currentAccount, $currentClient];
    }

    private function conflict(string $message): never
    {
        throw ValidationException::withMessages(['customer' => __('asaas.'.$message)])->status(409);
    }
}
