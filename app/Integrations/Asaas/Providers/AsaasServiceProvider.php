<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Providers;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Contracts\CustomerGatewayContract;
use App\Integrations\Asaas\Payment\Contracts\PaymentGatewayContract;
use App\Integrations\Asaas\Services\AsaasClientFactory;
use Illuminate\Contracts\Foundation\Application;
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
        $this->app->bind(CustomerGatewayContract::class, function (Application $app, array $parameters): CustomerGatewayContract {
            $account = $parameters['account'] ?? null;
            if (! $account instanceof AsaasAccount) {
                throw new LogicException('An explicit Asaas account is required for customer operations.');
            }

            return $app->make(AsaasClientFactory::class)->customer($account);
        });

        $this->app->bind(PaymentGatewayContract::class, function (Application $app, array $parameters): PaymentGatewayContract {
            $account = $parameters['account'] ?? null;
            if (! $account instanceof AsaasAccount) {
                throw new LogicException('An explicit Asaas account is required for payment operations.');
            }

            return $app->make(AsaasClientFactory::class)->payment($account);
        });
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        Http::macro('asaas', function (?string $apiKey = null, ?string $environment = null): PendingRequest {
            $configuration = config('services.asaas', []);
            if (func_num_args() > 0) {
                $configuration['api_key'] = $apiKey;
                $configuration['base_url'] = match ($environment) {
                    'sandbox' => 'https://api-sandbox.asaas.com/v3',
                    'production' => 'https://api.asaas.com/v3',
                    default => null,
                };
            }

            $headerRules = ['required', 'string', 'not_regex:/\A | \z|[\x00-\x1F\x7F]/'];
            $validator = Validator::make($configuration, [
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
