<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Providers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;
use LogicException;

class AsaasServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        Http::macro('asaas', function (): PendingRequest {
            $baseUrl = config('services.asaas.base_url');
            $apiKey = config('services.asaas.api_key');
            $userAgent = config('services.asaas.user_agent');
            $connectTimeout = config('services.asaas.connect_timeout');
            $timeout = config('services.asaas.timeout');

            if (! in_array($baseUrl, [
                'https://api-sandbox.asaas.com/v3',
                'https://api.asaas.com/v3',
            ], true)) {
                throw new LogicException('Configure a supported HTTPS URL for ASAAS_BASE_URL.');
            }

            foreach (['ASAAS_API_KEY' => $apiKey, 'ASAAS_USER_AGENT' => $userAgent] as $name => $value) {
                if (! is_string($value) || trim($value) === ''
                    || trim($value) !== $value || preg_match('/[\x00-\x1F\x7F]/', $value)) {
                    throw new LogicException('Configure a valid '.$name.'.');
                }
            }

            if (! is_int($connectTimeout) || ! is_int($timeout)
                || $connectTimeout < 1 || $timeout < $connectTimeout) {
                throw new LogicException('Configure positive Asaas timeouts with ASAAS_TIMEOUT >= ASAAS_CONNECT_TIMEOUT.');
            }

            return Http::baseUrl($baseUrl.'/')
                ->withHeaders(['access_token' => $apiKey, 'User-Agent' => $userAgent])
                ->acceptJson()
                ->asJson()
                ->connectTimeout($connectTimeout)
                ->timeout($timeout)
                ->withoutRedirecting();
        });
    }
}
