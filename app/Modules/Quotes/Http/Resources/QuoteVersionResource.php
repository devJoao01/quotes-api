<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Http\Resources;

use App\Modules\Quotes\Models\QuoteVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin QuoteVersion */
class QuoteVersionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'quote_id' => $this->quote_id,
            'version_number' => $this->version_number,
            'status' => $this->status,
            'client_snapshot' => $this->client_snapshot,
            'service_address' => $this->service_address,
            'description' => $this->description,
            'total_cents' => $this->total_cents,
            'payment_terms' => $this->payment_terms,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'approved_at' => $this->approved_at?->toIso8601String(),
            'client_feedback' => $this->client_feedback,
            'items' => QuoteItemResource::collection($this->whenLoaded('items')),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
