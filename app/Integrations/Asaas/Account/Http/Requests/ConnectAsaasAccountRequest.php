<?php

namespace App\Integrations\Asaas\Account\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ConnectAsaasAccountRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'environment' => ['required', 'string', Rule::in(['sandbox', 'production'])],
            'api_key' => ['required', 'string', 'max:8192', 'not_regex:/\A | \z|[\x00-\x1F\x7F]/'],
        ];
    }
}
