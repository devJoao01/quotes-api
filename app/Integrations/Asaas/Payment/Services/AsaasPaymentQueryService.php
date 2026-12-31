<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Payment\Services;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Models\AsaasCustomer;
use App\Integrations\Asaas\Payment\Models\AsaasPayment;
use App\Integrations\Asaas\Services\AsaasClientFactory;
use App\Modules\Clients\Models\Client;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use LogicException;

class AsaasPaymentQueryService
{
    public function __construct(private readonly AsaasClientFactory $factory) {}

    public function customerFor(AsaasAccount $account, Client $client): AsaasCustomer
    {
        Gate::authorize('view', $account);
        Gate::authorize('view', $client);
        $customer = $account->customers()->whereBelongsTo($client)->first();
        if ($customer === null) {
            throw ValidationException::withMessages(['payment' => __('asaas.payment_customer_unavailable')])->status(409);
        }

        return $customer;
    }

    public function find(AsaasAccount $account, AsaasPayment $payment): AsaasPayment
    {
        $account = $account->fresh() ?? abort(404);
        Gate::authorize('view', $account);
        $current = $account->payments()->with(['account', 'customer.client'])->whereKey($payment->getKey())->firstOrFail();
        Gate::authorize('view', $current->customer->client);

        return $current;
    }

    /** @return array{payment_id: int, encoded_image: string, payload: string, expires_at: string} */
    public function pixQrCode(AsaasAccount $account, AsaasPayment $payment): array
    {
        $payment = $this->find($account, $payment);
        $this->assertAvailable($payment);
        try {
            $gateway = $this->factory->payment($payment->account);
            $remote = $gateway->find($payment->external_id);
            $this->assertUnchanged($payment);
            if ($remote === null || $remote['deleted']
                || $remote['customer_external_id'] !== $payment->customer->external_id
                || $remote['external_reference'] !== $payment->external_reference
                || $remote['amount_cents'] !== $payment->amount_cents
                || $remote['due_date'] !== $payment->due_date->format('Y-m-d')
                || ! in_array($remote['payment_status'], ['PENDING', 'OVERDUE'], true)) {
                $this->unavailable();
            }
            $qr = $gateway->pixQrCode($payment->external_id);
            $this->assertUnchanged($payment);

            return ['payment_id' => $payment->getKey(), ...$qr];
        } catch (LogicException) {
            throw ValidationException::withMessages(['asaas_account' => __('asaas.connection_changed')]);
        }
    }

    private function assertAvailable(AsaasPayment $payment): void
    {
        if ($payment->account->disconnected_at !== null || blank($payment->account->api_key)) {
            throw ValidationException::withMessages(['asaas_account' => __('asaas.connection_changed')]);
        }
        if ($payment->creation_status !== 'created' || $payment->external_id === null
            || $payment->customer->status !== 'linked' || blank($payment->customer->external_id)
            || $payment->customer->document !== $payment->customer->client->document
            || ! in_array($payment->payment_status, ['PENDING', 'OVERDUE'], true)) {
            $this->unavailable();
        }
    }

    private function assertUnchanged(AsaasPayment $payment): void
    {
        $current = $this->find($payment->account, $payment);
        $this->assertAvailable($current);
        if ($current->account->connection_version !== $payment->account->connection_version) {
            throw ValidationException::withMessages(['asaas_account' => __('asaas.connection_changed')]);
        }
        if ($current->getRawOriginal() !== $payment->getRawOriginal()
            || ! $current->customer->is($payment->customer)
            || $current->customer->external_id !== $payment->customer->external_id
            || $current->customer->client_id !== $payment->customer->client_id) {
            $this->unavailable();
        }
    }

    private function unavailable(): never
    {
        throw ValidationException::withMessages(['payment' => __('asaas.payment_qr_unavailable')])->status(409);
    }
}
