<?php

namespace App\Integrations\Asaas\Payment\Models;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Models\AsaasCustomer;
use Database\Factories\AsaasPaymentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['external_reference', 'external_id', 'amount_cents', 'due_date', 'description', 'creation_status', 'payment_status', 'creation_started_at'])]
#[UseFactory(AsaasPaymentFactory::class)]
class AsaasPayment extends Model
{
    /** @use HasFactory<AsaasPaymentFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'due_date' => 'immutable_date',
            'creation_started_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<AsaasAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(AsaasAccount::class, 'asaas_account_id');
    }

    /** @return BelongsTo<AsaasCustomer, $this> */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(AsaasCustomer::class, 'asaas_customer_id');
    }
}
