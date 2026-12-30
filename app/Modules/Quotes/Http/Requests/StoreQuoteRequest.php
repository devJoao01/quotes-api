<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Http\Requests;

use App\Modules\Quotes\Models\Quote;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreQuoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Quote::class);
    }

    /**
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return [
            'client_id' => ['bail', 'required', 'integer', 'min:1', 'max:9223372036854775807', Rule::exists('clients', 'id')->where('user_id', $this->user()->getAuthIdentifier())],
            'service_address' => ['required', 'string'],
            'description' => ['required', 'string'],
            'total_cents' => ['required', 'integer', 'min:0', 'max:9223372036854775807'],
            'payment_terms' => ['nullable', 'string'],
            'items' => ['sometimes', 'array', 'list'],
            'items.*' => ['required', 'array:description'],
            'items.*.description' => ['required', 'string'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'client_id' => 'cliente',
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
