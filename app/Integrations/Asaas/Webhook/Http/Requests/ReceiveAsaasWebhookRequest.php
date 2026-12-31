<?php

namespace App\Integrations\Asaas\Webhook\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;

class ReceiveAsaasWebhookRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $account = $this->route('asaasAccount');
        $token = $this->header('asaas-access-token');
        abort_unless($account->disconnected_at === null && is_string($account->webhook_token)
            && is_string($token) && strlen($token) === 64
            && Hash::check($token, $account->webhook_token), 401, __('asaas.webhook_unauthorized'));
        abort_unless($this->isJson(), 415);
        abort_if(strlen($this->getContent()) > 262144, 413);

        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'id' => ['required', 'string', 'max:255'],
            'event' => ['required', 'string', 'max:80', 'regex:/^[A-Z][A-Z0-9_]+$/D'],
            'payment' => ['required_if:event,PAYMENT_CREATED,PAYMENT_UPDATED,PAYMENT_CONFIRMED,PAYMENT_RECEIVED,PAYMENT_OVERDUE,PAYMENT_DELETED,PAYMENT_RESTORED,PAYMENT_REFUNDED,PAYMENT_REFUND_IN_PROGRESS,PAYMENT_REFUND_REQUESTED,PAYMENT_RECEIVED_IN_CASH', 'array'],
            'payment.id' => ['required_with:payment', 'string', 'regex:/^pay_[a-zA-Z0-9_]+$/D', 'max:255'],
            'payment.externalReference' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->json()->all();
    }
}
