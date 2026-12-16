<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Requests;

use App\Modules\Clients\Http\Requests\Concerns\NormalizesBrazilianInputs;
use App\Rules\BrazilianDocument;
use App\Rules\BrazilianPhone;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StoreClientRequest extends FormRequest
{
    use NormalizesBrazilianInputs;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string|ValidationRule>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'document' => ['bail', 'nullable', 'string', 'max:255', new BrazilianDocument, 'unique:clients,document'],
            'email' => ['nullable', 'string', 'email', 'max:255'],
            'phone' => ['bail', 'nullable', 'string', 'max:255', new BrazilianPhone],
            'address' => ['nullable', 'string'],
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
