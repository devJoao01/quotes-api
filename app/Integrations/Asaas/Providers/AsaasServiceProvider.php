<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Providers;

use App\Integrations\Asaas\Adapters\AsaasCustomerAdapter;
use App\Integrations\Asaas\Contracts\CustomerGatewayContract;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rule;
use LogicException;

class AsaasServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CustomerGatewayContract::class, AsaasCustomerAdapter::class);
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        Http::macro('asaas', function (): PendingRequest {
            $headerRules = ['required', 'string', 'not_regex:/\A | \z|[\x00-\x1F\x7F]/'];
            $validator = Validator::make(config('services.asaas', []), [
                'base_url' => ['required', 'string', Rule::in([
                    'https://api-sandbox.asaas.com/v3',
                    'https://api.asaas.com/v3',
                ])],
                'api_key' => $headerRules,
                'user_agent' => $headerRules,
                'connect_timeout' => ['required', 'integer:strict', 'min:1'],
                'timeout' => ['required', 'integer:strict', 'min:1', 'gte:connect_timeout'],
            ]);
            if ($validator->fails()) {
                throw new LogicException('Configure valid Asaas credentials, URL, User-Agent and timeouts.');
            }
            $settings = $validator->validated();

            return Http::baseUrl($settings['base_url'].'/')
                ->withHeaders([
                    'access_token' => $settings['api_key'],
                    'User-Agent' => $settings['user_agent'],
                ])
                ->acceptJson()
                ->asJson()
                ->connectTimeout($settings['connect_timeout'])
                ->timeout($settings['timeout'])
                ->withoutRedirecting();
        });
    }
}
