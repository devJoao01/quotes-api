<?php

declare(strict_types=1);

namespace App\Modules\Materials\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;

class UpdateMaterialRequest extends StoreMaterialRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = parent::rules();
        $rules['name'] = ['sometimes', ...$rules['name']];
        $rules['quantity'] = ['sometimes', ...$rules['quantity']];
        $rules['image'][] = 'prohibited_if:remove_image,true';
        $rules['remove_image'] = ['sometimes', 'boolean'];

        return $rules;
    }
}
