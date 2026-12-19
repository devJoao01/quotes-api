<?php

declare(strict_types=1);

namespace App\Modules\Materials\Http\Resources;

use App\Integrations\Storage\Contracts\FileStorageContract;
use App\Modules\Materials\Models\QuoteMaterial;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin QuoteMaterial */
class MaterialResource extends JsonResource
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
            'quote_id' => $this->quote_id,
            'name' => $this->name,
            'quantity' => $this->quantity,
            'image_url' => $this->image_key === null ? null : app(FileStorageContract::class)
                ->temporaryUrl($this->image_key, now()->addMinutes(10)),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
