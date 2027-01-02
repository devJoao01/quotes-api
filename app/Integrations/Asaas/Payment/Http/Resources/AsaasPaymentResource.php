<?php

namespace App\Integrations\Asaas\Payment\Http\Resources;

use App\Integrations\Asaas\Payment\Models\AsaasPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin AsaasPayment */
class AsaasPaymentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'asaas_account_id' => $this->asaas_account_id,
            'asaas_customer_id' => $this->asaas_customer_id,
            'external_reference' => $this->external_reference,
            'external_id' => $this->external_id,
            'amount_cents' => $this->amount_cents,
            'due_date' => $this->due_date->format('Y-m-d'),
            'description' => $this->description,
            'creation_status' => $this->creation_status,
            'payment_status' => $this->payment_status,
            'creation_started_at' => $this->creation_started_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
