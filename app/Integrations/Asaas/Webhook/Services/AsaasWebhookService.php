<?php

namespace App\Integrations\Asaas\Webhook\Services;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Webhook\Jobs\ProcessAsaasWebhook;
use App\Modules\Auth\Models\User;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AsaasWebhookService
{
    public const EVENTS = [
        'PAYMENT_CREATED', 'PAYMENT_UPDATED', 'PAYMENT_CONFIRMED', 'PAYMENT_RECEIVED', 'PAYMENT_OVERDUE',
        'PAYMENT_DELETED', 'PAYMENT_RESTORED', 'PAYMENT_REFUNDED', 'PAYMENT_REFUND_IN_PROGRESS',
        'PAYMENT_REFUND_REQUESTED', 'PAYMENT_RECEIVED_IN_CASH',
    ];

    public function rotateToken(AsaasAccount $account): string
    {
        return DB::transaction(function () use ($account): string {
            User::query()->whereKey($account->user_id)->lockForUpdate()->firstOrFail();
            $current = AsaasAccount::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
            Gate::authorize('view', $current);
            if ($current->disconnected_at !== null || blank($current->api_key)) {
                throw ValidationException::withMessages(['asaas_account' => __('asaas.connection_changed')]);
            }
            $token = Str::random(64);
            $current->forceFill(['webhook_token' => $token])->save();

            return $token;
        });
    }

    /** @param array{id: string, event: string, payment?: array{id: string, externalReference?: string|null}} $data */
    public function receive(AsaasAccount $account, array $data): void
    {
        DB::transaction(function () use ($account, $data): void {
            User::query()->whereKey($account->user_id)->lockForUpdate()->firstOrFail();
            $current = AsaasAccount::query()->whereKey($account->getKey())->lockForUpdate()->firstOrFail();
            abort_unless($current->disconnected_at === null && $current->webhook_token !== null
                && $current->webhook_token === $account->webhook_token, 401, __('asaas.webhook_unauthorized'));
            $supported = in_array($data['event'], self::EVENTS, true);
            $event = $current->webhookEvents()->firstOrCreate(['external_id' => $data['id']], [
                'event' => $data['event'],
                'payment_external_id' => $data['payment']['id'] ?? null,
                'payment_reference' => $data['payment']['externalReference'] ?? null,
                'status' => $supported ? 'pending' : 'ignored',
                'processed_at' => $supported ? null : now(),
            ]);
            if (! $event->wasRecentlyCreated || ! $supported) {
                return;
            }

            Bus::dispatch(new ProcessAsaasWebhook($event->getKey(), $current->getKey()));
        });
    }
}
