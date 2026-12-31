<?php

namespace App\Integrations\Asaas\Customer\Models;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Payment\Models\AsaasPayment;
use App\Modules\Clients\Models\Client;
use Database\Factories\AsaasCustomerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable(['document', 'external_reference', 'external_id', 'status', 'creation_started_at', 'linked_at'])]
#[UseFactory(AsaasCustomerFactory::class)]
class AsaasCustomer extends Model
{
    /** @use HasFactory<AsaasCustomerFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'creation_started_at' => 'immutable_datetime',
            'linked_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<AsaasAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(AsaasAccount::class, 'asaas_account_id');
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return HasMany<AsaasPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(AsaasPayment::class);
    }
}
