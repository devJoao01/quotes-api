<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Services;

use App\Integrations\Asaas\Models\AsaasAccount;
use App\Integrations\Asaas\Models\AsaasCustomer;
use App\Integrations\Asaas\Models\AsaasPayment;
use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AsaasPaymentCreationService
{
    /** @param array{external_reference: string, amount_cents: int, due_date: string, description?: string|null} $data */
    public function claim(AsaasAccount $account, AsaasCustomer $customer, array $data): AsaasPayment
    {
        $data = Validator::make($data, [
            'external_reference' => ['required', 'string', 'uuid'],
            'amount_cents' => ['required', 'integer:strict', 'between:1,999999999999'],
            'due_date' => ['required', 'string', 'date_format:Y-m-d'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
        ])->validate();
        $data = [
            'external_reference' => Str::lower($data['external_reference']),
            'amount_cents' => $data['amount_cents'],
            'due_date' => $data['due_date'],
            'description' => $data['description'] ?? null,
        ];

        try {
            return DB::transaction(function () use ($account, $customer, $data): AsaasPayment {
                [$account, $customer] = $this->lockedContext($account, $customer);
                $payment = $account->payments()->where('external_reference', $data['external_reference'])->lockForUpdate()->first();
                if ($payment === null) {
                    $payment = $account->payments()->make($data);
                    $payment->customer()->associate($customer);
                    $payment->creation_status = 'pending';
                    $payment->save();
                }
                if (! $payment->customer->is($customer) || $this->intentData($payment) !== $data) {
                    $this->conflict('payment_conflict');
                }
                $payment->setRelation('account', $account)->setRelation('customer', $customer);
                if ($payment->creation_status === 'created' && $payment->external_id !== null) {
                    return $payment;
                }
                if ($payment->creation_status !== 'pending' || $payment->external_id !== null) {
                    $this->conflict('payment_uncertain');
                }

                $payment->update(['creation_status' => 'creating', 'creation_started_at' => now()]);

                return $payment;
            });
        } catch (UniqueConstraintViolationException) {
            $this->conflict('payment_conflict');
        }
    }

    /** @param array{external_id: string, customer_external_id: string, external_reference: string|null, amount_cents: int, due_date: string, billing_type: string, payment_status: string, deleted: bool} $response */
    public function complete(AsaasPayment $payment, array $response): AsaasPayment
    {
        try {
            return DB::transaction(function () use ($payment, $response): AsaasPayment {
                [$account, $customer] = $this->lockedContext($payment->account, $payment->customer);
                $current = $account->payments()->whereBelongsTo($customer, 'customer')
                    ->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();
                if ($current->creation_status !== 'creating' || $current->external_id !== null
                    || $this->intentData($current) !== $this->intentData($payment)
                    || $response['customer_external_id'] !== $customer->external_id
                    || $response['external_reference'] !== $current->external_reference
                    || $response['amount_cents'] !== $current->amount_cents
                    || $response['due_date'] !== $current->due_date->format('Y-m-d')
                    || $response['billing_type'] !== 'PIX' || $response['deleted']) {
                    $this->conflict('payment_conflict');
                }
                $current->update([
                    'external_id' => $response['external_id'],
                    'creation_status' => 'created',
                    'payment_status' => $response['payment_status'],
                ]);

                return $current;
            });
        } catch (UniqueConstraintViolationException) {
            $this->conflict('payment_conflict');
        }
    }

    public function fail(AsaasPayment $payment, bool $outcomeUnknown): void
    {
        AsaasPayment::query()->whereKey($payment->getKey())
            ->whereBelongsTo($payment->account, 'account')->whereBelongsTo($payment->customer, 'customer')
            ->where('creation_status', 'creating')->whereNull('external_id')
            ->update([
                'creation_status' => $outcomeUnknown ? 'uncertain' : 'pending',
                'creation_started_at' => $outcomeUnknown ? $payment->creation_started_at : null,
            ]);
    }

    /** @return array{AsaasAccount, AsaasCustomer} */
    private function lockedContext(AsaasAccount $account, AsaasCustomer $customer): array
    {
        User::query()->whereKey($account->user_id)->lockForUpdate()->firstOrFail();
        $currentAccount = AsaasAccount::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
        $client = Client::query()->whereKey($customer->client_id)->lockForUpdate()->firstOrFail();
        $currentCustomer = $currentAccount->customers()->whereBelongsTo($client)
            ->whereKey($customer->getKey())->lockForUpdate()->firstOrFail();
        Gate::authorize('view', $currentAccount);
        Gate::authorize('view', $client);

        if ($currentAccount->disconnected_at !== null || blank($currentAccount->api_key)
            || $currentAccount->connection_version !== $account->connection_version) {
            throw ValidationException::withMessages(['asaas_account' => __('asaas.connection_changed')]);
        }
        if ($currentCustomer->status !== 'linked' || $currentCustomer->document !== $client->document
            || $currentCustomer->external_id !== $customer->external_id
            || Validator::make(['id' => $currentCustomer->external_id], [
                'id' => ['required', 'string', 'regex:/^cus_[a-zA-Z0-9]+$/D'],
            ])->fails()) {
            $this->conflict('payment_customer_unavailable');
        }

        return [$currentAccount, $currentCustomer];
    }

    /** @return array{external_reference: string, amount_cents: int, due_date: string, description: string|null} */
    private function intentData(AsaasPayment $payment): array
    {
        return [
            'external_reference' => $payment->external_reference,
            'amount_cents' => $payment->amount_cents,
            'due_date' => $payment->due_date->format('Y-m-d'),
            'description' => $payment->description,
        ];
    }

    private function conflict(string $message): never
    {
        throw ValidationException::withMessages(['payment' => __('asaas.'.$message)])->status(409);
    }
}
