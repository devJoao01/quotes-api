<?php

declare(strict_types=1);

namespace App\Modules\Materials\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class MaterialSuggestionResource extends JsonResource
{
    /**
     * @return array{code: int, name: string, unit: string, image_url: string|null}
     */
    public function toArray(Request $request): array
    {
        return [
            'code' => $this->resource['code'],
            'name' => $this->resource['name'],
            'unit' => $this->resource['unit'],
            'image_url' => $this->resource['image_url'] ?? null,
        ];
    }
}
