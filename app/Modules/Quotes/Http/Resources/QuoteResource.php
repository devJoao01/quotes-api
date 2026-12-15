<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Http\Resources;

use App\Modules\Quotes\Models\Quote;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Quote */
class QuoteResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'client_id' => $this->client_id,
            'number' => $this->number,
            'work_status' => $this->work_status,
            'approved_version_id' => $this->approved_version_id,
            'completed_at' => $this->completed_at?->toIso8601String(),
            'versions' => QuoteVersionResource::collection($this->whenLoaded('versions')),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
