<?php

namespace App\Integrations\Asaas\Payment\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AsaasPixQrCodeResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'payment_id' => $this->resource['payment_id'],
            'encoded_image' => $this->resource['encoded_image'],
            'payload' => $this->resource['payload'],
            'expires_at' => $this->resource['expires_at'],
        ];
    }
}
