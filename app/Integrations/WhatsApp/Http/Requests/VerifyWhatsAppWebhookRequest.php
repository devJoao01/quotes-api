<?php

declare(strict_types=1);

namespace App\Integrations\WhatsApp\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class VerifyWhatsAppWebhookRequest extends FormRequest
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
            'hub_mode' => ['required', 'string', 'in:subscribe'],
            'hub_verify_token' => ['required', 'string'],
            'hub_challenge' => ['required', 'string', 'max:1024'],
        ];
    }

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->query();
    }
}
