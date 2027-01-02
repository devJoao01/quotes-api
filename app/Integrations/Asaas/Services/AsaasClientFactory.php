<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Services;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Adapters\AsaasCustomerAdapter;
use App\Integrations\Asaas\Customer\Contracts\CustomerGatewayContract;
use App\Integrations\Asaas\Exceptions\AsaasConnectionChangedException;
use App\Integrations\Asaas\Payment\Adapters\AsaasPaymentAdapter;
use App\Integrations\Asaas\Payment\Contracts\PaymentGatewayContract;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use LogicException;

class AsaasClientFactory
{
    public function make(string $apiKey, string $environment): PendingRequest
    {
        return Http::asaas($apiKey, $environment);
    }

    public function customer(AsaasAccount $account): CustomerGatewayContract
    {
        return new AsaasCustomerAdapter($this->forAccount($account));
    }

    public function payment(AsaasAccount $account): PaymentGatewayContract
    {
        return new AsaasPaymentAdapter(new AsaasHttpClient($this->forAccount($account, $account->connection_version)));
    }

    private function forAccount(AsaasAccount $account, ?string $expectedVersion = null): PendingRequest
    {
        if ($account->exists) {
            $account = $account->fresh();
            if ($account === null) {
                throw new LogicException('A connected Asaas account is required.');
            }
        }

        if ($expectedVersion !== null && $account->connection_version !== $expectedVersion) {
            throw new AsaasConnectionChangedException('The Asaas connection has changed. Resolve a fresh account gateway.');
        }

        $apiKey = $account->api_key;
        $environment = $account->environment;
        if ($account->disconnected_at !== null || ! is_string($apiKey) || trim($apiKey) === '' || ! is_string($environment)) {
            throw new LogicException('A connected Asaas account is required.');
        }

        $client = $this->make($apiKey, $environment);
        if ($account->exists) {
            $version = $account->connection_version;
            $client->beforeSending(function () use ($account, $version): void {
                $current = $account->fresh();
                if ($current === null || $current->disconnected_at !== null || $current->connection_version !== $version) {
                    throw new AsaasConnectionChangedException('The Asaas connection has changed. Resolve a fresh account gateway.');
                }
            });
        }

        return $client;
    }
}
