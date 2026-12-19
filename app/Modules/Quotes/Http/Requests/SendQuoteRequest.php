<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SendQuoteRequest extends FormRequest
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
            'send_whatsapp' => ['sometimes', 'boolean'],
            'include_materials' => ['sometimes', 'boolean'],
            'whatsapp_opt_in' => ['accepted_if:send_whatsapp,true'],
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['send_whatsapp' => 'envio por WhatsApp', 'whatsapp_opt_in' => 'autorização de contato pelo WhatsApp', 'include_materials' => 'inclusão da lista de materiais'];
    }
}
