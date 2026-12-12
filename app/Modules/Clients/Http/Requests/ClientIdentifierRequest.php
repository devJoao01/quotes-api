<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http\Requests;

use App\Modules\Clients\Models\Client;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Http\FormRequest;

class ClientIdentifierRequest extends FormRequest
{
    private int $clientId;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [];
    }

    public function clientId(): int
    {
        return $this->clientId;
    }

    protected function passedValidation(): void
    {
        $clientId = filter_var($this->route('id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($clientId === false) {
            throw (new ModelNotFoundException)->setModel(Client::class);
        }

        $this->clientId = $clientId;
    }
}
