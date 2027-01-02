<?php

namespace App\Integrations\Asaas\Payment\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

class StoreAsaasPaymentRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        Gate::authorize('view', $this->route('asaasAccount'));
        Gate::authorize('view', $this->route('client'));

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
            'external_reference' => ['required', 'string', 'uuid'],
            'amount_cents' => ['required', 'integer:strict', 'between:1,999999999999'],
            'due_date' => ['required', 'string', 'date_format:Y-m-d'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
