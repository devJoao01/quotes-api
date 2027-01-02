<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Customer\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

class AsaasCustomerLookupResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'client_id' => $this->resource['client_id'],
            'asaas_account_id' => $this->resource['asaas_account_id'],
            'status' => $this->resource['status'],
            'customer' => $this->resource['customer'] === null ? null : Arr::only($this->resource['customer'], [
                'external_id', 'name', 'document', 'email', 'phone', 'external_reference', 'deleted',
            ]),
        ];
    }
}
