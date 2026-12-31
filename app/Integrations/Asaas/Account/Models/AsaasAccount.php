<?php

namespace App\Integrations\Asaas\Account\Models;

use App\Integrations\Asaas\Account\Policies\AsaasAccountPolicy;
use App\Integrations\Asaas\Customer\Models\AsaasCustomer;
use App\Integrations\Asaas\Payment\Models\AsaasPayment;
use App\Integrations\Asaas\Webhook\Models\AsaasWebhookEvent;
use App\Modules\Auth\Models\User;
use Database\Factories\AsaasAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['environment', 'agency', 'account', 'account_digit', 'api_key', 'connection_version', 'verified_at', 'disconnected_at'])]
#[Hidden(['api_key', 'webhook_token'])]
#[UseFactory(AsaasAccountFactory::class)]
#[UsePolicy(AsaasAccountPolicy::class)]
class AsaasAccount extends Model
{
    /** @use HasFactory<AsaasAccountFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'webhook_token' => 'hashed',
            'verified_at' => 'immutable_datetime',
            'disconnected_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<AsaasCustomer, $this> */
    public function customers(): HasMany
    {
        return $this->hasMany(AsaasCustomer::class);
    }

    /** @return HasMany<AsaasPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(AsaasPayment::class);
    }

    /** @return HasMany<AsaasWebhookEvent, $this> */
    public function webhookEvents(): HasMany
    {
        return $this->hasMany(AsaasWebhookEvent::class);
    }
}
