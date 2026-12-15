<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateQuoteRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'service_address' => ['sometimes', 'required', 'string'],
            'description' => ['sometimes', 'required', 'string'],
            'total_cents' => ['sometimes', 'required', 'integer', 'min:0', 'max:9223372036854775807'],
            'payment_terms' => ['sometimes', 'nullable', 'string'],
            'items' => ['sometimes', 'array', 'list'],
            'items.*' => ['required', 'array:description'],
            'items.*.description' => ['required', 'string'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'service_address' => 'endereço do serviço',
            'description' => 'descrição',
            'total_cents' => 'valor total em centavos',
            'payment_terms' => 'condições de pagamento',
            'items' => 'itens de serviço',
            'items.*' => 'item de serviço',
            'items.*.description' => 'descrição do item de serviço',
        ];
    }
}
