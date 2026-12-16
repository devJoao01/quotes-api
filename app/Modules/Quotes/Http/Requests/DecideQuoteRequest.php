<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Http\Requests;

use Illuminate\Support\Arr;

class DecideQuoteRequest extends ApprovalQuoteRequest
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
            ...parent::rules(),
            'decision' => ['required', 'string', 'in:approved,rejected'],
            'feedback' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return [
            ...Arr::only($this->getInputSource()->all(), ['decision', 'feedback']),
            'version' => $this->query('version'),
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return ['decision' => 'decisão', 'feedback' => 'observação'];
    }
}
