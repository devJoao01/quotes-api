<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Http\Resources;

use App\Modules\Quotes\Models\QuoteItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin QuoteItem */
class QuoteItemResource extends JsonResource
{
    /**
     * @return array{id: int, description: string, position: int}
     */
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'description' => $this->description, 'position' => $this->position];
    }
}
