<?php

declare(strict_types=1);

namespace App\Modules\Materials\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ShowMaterialSuggestionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'code' => ['bail', 'required', 'string', 'regex:~\A[1-9][0-9]*\z~', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array{code: string}
     */
    public function attributes(): array
    {
        return ['code' => 'código'];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['code' => $this->route('code')]);
    }
}
