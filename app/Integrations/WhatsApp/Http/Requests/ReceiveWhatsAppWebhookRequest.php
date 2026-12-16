<?php

declare(strict_types=1);

namespace App\Integrations\WhatsApp\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ReceiveWhatsAppWebhookRequest extends FormRequest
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
            'object' => ['required', 'string'],
            'entry' => ['present', 'array', 'list'],
            'entry.*' => ['array'],
            'entry.*.changes' => ['sometimes', 'array', 'list'],
            'entry.*.changes.*' => ['array'],
            'entry.*.changes.*.field' => ['required', 'string'],
            'entry.*.changes.*.value' => ['required', 'array'],
            'entry.*.changes.*.value.messaging_product' => ['sometimes', 'string'],
            'entry.*.changes.*.value.metadata' => ['sometimes', 'array'],
            'entry.*.changes.*.value.metadata.phone_number_id' => ['sometimes', 'string'],
            'entry.*.changes.*.value.statuses' => ['sometimes', 'array', 'list'],
            'entry.*.changes.*.value.statuses.*' => ['array'],
            'entry.*.changes.*.value.statuses.*.id' => ['required', 'string', 'max:512'],
            'entry.*.changes.*.value.statuses.*.status' => ['required', 'string', 'max:32'],
            'entry.*.changes.*.value.statuses.*.timestamp' => ['required', 'string', 'regex:/^[0-9]{1,20}$/D'],
            'entry.*.changes.*.value.statuses.*.errors' => ['sometimes', 'array', 'list'],
            'entry.*.changes.*.value.statuses.*.errors.*' => ['array'],
            'entry.*.changes.*.value.statuses.*.errors.*.code' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->json()->all();
    }
}
