<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Requests\Concerns;

use App\Rules\BrazilianDocument;
use App\Rules\BrazilianPhone;
use Illuminate\Foundation\Http\FormRequest;

/** @mixin FormRequest */
trait NormalizesBrazilianInputs
{
    protected function prepareForValidation(): void
    {
        foreach (['document' => BrazilianDocument::class, 'phone' => BrazilianPhone::class] as $field => $rule) {
            if ($this->has($field)) {
                $this->merge([$field => $rule::normalize($this->input($field))]);
            }
        }
    }
}
