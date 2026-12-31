<?php

declare(strict_types=1);

namespace App\Integrations\WhatsApp\Services;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;

class WhatsAppWebhookService
{
    /** @param array{hub_mode: string, hub_verify_token: string, hub_challenge: string} $data */
    public function verify(array $data): string
    {
        $token = config('services.whatsapp.webhook_verify_token');
        abort_if(! is_string($token) || trim($token) === '', 503, __('whatsapp.webhook_not_configured'));
        abort_unless(hash_equals($token, $data['hub_verify_token']), 403, __('whatsapp.verification_failed'));

        return $data['hub_challenge'];
    }

    /** @param array<string, mixed> $payload */
    public function receive(array $payload): void
    {
        if ($payload['object'] !== 'whatsapp_business_account') {
            return;
        }

        $phoneNumberId = config('services.whatsapp.phone_number_id');
        abort_if(! is_string($phoneNumberId) || trim($phoneNumberId) === '', 503, __('whatsapp.webhook_not_configured'));

        foreach ($payload['entry'] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'];
                if ($change['field'] !== 'messages' || ($value['messaging_product'] ?? null) !== 'whatsapp'
                    || data_get($value, 'metadata.phone_number_id') !== $phoneNumberId) {
                    continue;
                }

                foreach ($value['statuses'] ?? [] as $status) {
                    if (! in_array($status['status'], ['sent', 'delivered', 'read', 'failed'], true)) {
                        continue;
                    }

                    $this->logStatus($status);
                }
            }
        }
    }

    /** @param array<string, mixed> $status */
    private function logStatus(array $status): void
    {
        $context = [
            'provider_message_id' => $status['id'],
            'status' => $status['status'],
            'provider_timestamp' => $status['timestamp'],
        ];

        if ($status['status'] === 'failed') {
            $errors = is_array($status['errors'] ?? null) ? $status['errors'] : [];
            $context['error_codes'] = array_values(array_filter(Arr::pluck($errors, 'code'), is_int(...)));
            Log::warning('whatsapp.webhook.status', $context);

            return;
        }

        Log::info('whatsapp.webhook.status', $context);
    }
}
