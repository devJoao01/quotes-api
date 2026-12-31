<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Requests;

use App\Modules\Clients\Http\Requests\Concerns\NormalizesBrazilianInputs;
use App\Rules\BrazilianDocument;
use App\Rules\BrazilianPhone;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

class UpdateClientRequest extends FormRequest
{
    use NormalizesBrazilianInputs;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string|Unique|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'document' => [
                'sometimes',
                'bail',
                'nullable',
                'string',
                'max:255',
                new BrazilianDocument,
                Rule::unique('clients', 'document')->where('user_id', $this->user()->getAuthIdentifier())->ignore($this->route('client')),
            ],
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:255'],
            'phone' => ['sometimes', 'bail', 'nullable', 'string', 'max:255', new BrazilianPhone],
            'address' => ['sometimes', 'nullable', 'string'],
        ];
    }

    /**
     * @return array{document: string}
     */
    public function attributes(): array
    {
        return ['document' => 'CPF/CNPJ'];
    }
}
