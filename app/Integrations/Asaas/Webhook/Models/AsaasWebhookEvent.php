<?php

namespace App\Integrations\Asaas\Webhook\Models;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use Database\Factories\AsaasWebhookEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['external_id', 'event', 'payment_external_id', 'payment_reference', 'status', 'attempts', 'last_error', 'processed_at'])]
#[UseFactory(AsaasWebhookEventFactory::class)]
class AsaasWebhookEvent extends Model
{
    /** @use HasFactory<AsaasWebhookEventFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return ['attempts' => 'integer', 'processed_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<AsaasAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(AsaasAccount::class, 'asaas_account_id');
    }
}
