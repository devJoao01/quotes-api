<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Account\Adapters;

use App\Integrations\Asaas\Exceptions\AsaasRequestException;
use App\Integrations\Asaas\Services\AsaasClientFactory;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Validator;

class AsaasAccountAdapter
{
    public function __construct(private readonly AsaasClientFactory $clients) {}

    /** @return array{agency: string, account: string, account_digit: string} */
    public function identify(string $apiKey, string $environment): array
    {
        try {
            $response = $this->clients->make($apiKey, $environment)->get('myAccount/accountNumber');
        } catch (ConnectionException) {
            throw new AsaasRequestException('identify_account', 'connection');
        }

        if (! $response->successful()) {
            $category = match (true) {
                $response->unauthorized() || $response->forbidden() => 'authentication',
                $response->tooManyRequests() => 'rate_limited',
                $response->serverError() || $response->requestTimeout() => 'unavailable',
                default => 'invalid_response',
            };

            throw new AsaasRequestException('identify_account', $category, $response->status());
        }

        $data = $response->json();
        $validator = Validator::make(['account' => $data], [
            'account' => ['required', 'array'],
            'account.agency' => ['required', 'string', 'max:64'],
            'account.account' => ['required', 'string', 'max:64'],
            'account.accountDigit' => ['required', 'string', 'max:64'],
        ]);
        if ($validator->fails()) {
            throw new AsaasRequestException('identify_account', 'invalid_response', $response->status());
        }

        return [
            'agency' => $data['agency'],
            'account' => $data['account'],
            'account_digit' => $data['accountDigit'],
        ];
    }
}
