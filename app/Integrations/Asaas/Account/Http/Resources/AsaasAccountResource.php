<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Account\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AsaasAccountResource extends JsonResource
{
    /** @return array{id: mixed, environment: string, connected: bool, verified_at: string|null, disconnected_at: string|null} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'environment' => $this->environment,
            'connected' => $this->disconnected_at === null,
            'verified_at' => $this->verified_at?->toIso8601String(),
            'disconnected_at' => $this->disconnected_at?->toIso8601String(),
        ];
    }
}
