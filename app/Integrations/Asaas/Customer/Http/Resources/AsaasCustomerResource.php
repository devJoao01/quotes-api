<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Customer\Http\Resources;

use App\Integrations\Asaas\Customer\Models\AsaasCustomer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin AsaasCustomer */
class AsaasCustomerResource extends JsonResource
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
            'client_id' => $this->client_id,
            'asaas_account_id' => $this->asaas_account_id,
            'external_id' => $this->external_id,
            'status' => $this->status,
            'linked_at' => $this->linked_at?->toIso8601String(),
        ];
    }
}
