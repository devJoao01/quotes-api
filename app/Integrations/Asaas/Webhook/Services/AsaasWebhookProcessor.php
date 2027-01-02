<?php

namespace App\Integrations\Asaas\Webhook\Services;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Models\AsaasCustomer;
use App\Integrations\Asaas\Exceptions\AsaasRequestException;
use App\Integrations\Asaas\Payment\Models\AsaasPayment;
use App\Integrations\Asaas\Services\AsaasClientFactory;
use App\Integrations\Asaas\Webhook\Models\AsaasWebhookEvent;
use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class AsaasWebhookProcessor
{
    public function __construct(private readonly AsaasClientFactory $factory) {}

    public function process(int $eventId, int $accountId): void
    {
        $event = AsaasWebhookEvent::query()->where('asaas_account_id', $accountId)->findOrFail($eventId);
        if (in_array($event->status, ['processed', 'ignored'], true)) {
            return;
        }
        $event->increment('attempts');
        try {
            $this->synchronize($event);
        } catch (Throwable $exception) {
            AsaasWebhookEvent::query()->whereKey($eventId)->whereIn('status', ['pending', 'error'])
                ->update(['last_error' => $exception instanceof AsaasRequestException ? $exception->category : 'processing_failed']);
            throw $exception;
        }
    }

    private function synchronize(AsaasWebhookEvent $event): void
    {
        $account = $event->account;
        if ($account->disconnected_at !== null || blank($account->api_key)) {
            throw new RuntimeException('The Asaas account must be connected before processing events.');
        }
        $payment = $account->payments()->with('customer.client')->where('external_id', $event->payment_external_id)->first();
        if ($payment === null) {
            if ((Str::isUuid($event->payment_reference ?? '') && $account->payments()
                ->where('external_reference', $event->payment_reference)->exists())
                || $account->payments()->whereIn('creation_status', ['creating', 'uncertain'])->exists()) {
                throw new RuntimeException('The local payment creation must finish before processing this event.');
            }
            $event->update(['status' => 'ignored', 'processed_at' => now(), 'last_error' => null]);

            return;
        }
        if ($payment->creation_status !== 'created' || $payment->customer->status !== 'linked'
            || $payment->customer->document !== $payment->customer->client->document
            || (string) $payment->customer->client->user_id !== (string) $account->user_id) {
            throw new RuntimeException('The local payment context is not valid for webhook processing.');
        }
        $remote = $this->factory->payment($account)->find($payment->external_id);
        if ($remote === null || $remote['customer_external_id'] !== $payment->customer->external_id
            || $remote['external_reference'] !== $payment->external_reference
            || $remote['amount_cents'] !== $payment->amount_cents
            || $remote['due_date'] !== $payment->due_date->format('Y-m-d')) {
            throw new RuntimeException('The current Asaas payment does not match the local payment.');
        }
        $this->complete($event, $account, $payment, $remote['deleted'] ? 'DELETED' : $remote['payment_status']);
    }

    private function complete(AsaasWebhookEvent $event, AsaasAccount $account, AsaasPayment $payment, string $status): void
    {
        DB::transaction(function () use ($event, $account, $payment, $status): void {
            User::query()->whereKey($account->user_id)->lockForUpdate()->firstOrFail();
            $currentAccount = AsaasAccount::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
            $client = Client::query()->whereKey($payment->customer->client_id)->lockForUpdate()->firstOrFail();
            $customer = AsaasCustomer::query()->whereBelongsTo($currentAccount, 'account')
                ->whereKey($payment->asaas_customer_id)->lockForUpdate()->firstOrFail();
            $current = $currentAccount->payments()->whereKey($payment->getKey())->lockForUpdate()->firstOrFail();
            $currentEvent = $currentAccount->webhookEvents()->whereKey($event->getKey())->lockForUpdate()->firstOrFail();
            if (in_array($currentEvent->status, ['processed', 'ignored'], true)) {
                return;
            }
            if ($currentAccount->disconnected_at !== null || blank($currentAccount->api_key)
                || $currentAccount->connection_version !== $account->connection_version
                || $current->getRawOriginal() !== $payment->getRawOriginal()
                || $customer->status !== 'linked' || $customer->external_id !== $payment->customer->external_id
                || $customer->client_id !== $payment->customer->client_id
                || $customer->document !== $client->document
                || (string) $client->user_id !== (string) $currentAccount->user_id) {
                throw new RuntimeException('The Asaas payment context changed during event processing.');
            }

            if ($current->payment_status !== $status) {
                $current->update(['payment_status' => $status]);
            }
            $currentEvent->update(['status' => 'processed', 'processed_at' => now(), 'last_error' => null]);
        });
    }
}
