<?php

declare(strict_types=1);

namespace App\Modules\Materials\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class IndexMaterialSuggestionRequest extends FormRequest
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
            'query' => ['nullable', 'string', 'max:255'],
            'unit' => ['nullable', 'string', 'max:24', 'regex:~\A[A-Z0-9/.\-]+\z~'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:2147483647'],
        ];
    }

    /**
     * @return array{query: string, unit: string, per_page: string, page: string}
     */
    public function attributes(): array
    {
        return [
            'query' => 'busca',
            'unit' => 'unidade',
            'per_page' => 'itens por página',
            'page' => 'página',
        ];
    }

    /**
     * @return array{query: string|null, unit: string|null, per_page: int, page: int}
     */
    public function filters(): array
    {
        $validated = $this->validated();

        return [
            'query' => $validated['query'] ?? null,
            'unit' => $validated['unit'] ?? null,
            'per_page' => (int) ($validated['per_page'] ?? 15),
            'page' => (int) ($validated['page'] ?? 1),
        ];
    }

    protected function prepareForValidation(): void
    {
        $query = $this->input('query');
        $unit = $this->input('unit');

        if (is_string($query)) {
            $this->merge(['query' => trim($query)]);
        }

        if (is_string($unit)) {
            $this->merge(['unit' => strtoupper(trim($unit))]);
        }
    }
}
