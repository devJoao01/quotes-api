<?php

declare(strict_types=1);

namespace App\Integrations\Sinpres\Providers;

use App\Integrations\Sinpres\Adapters\SinpresClient;
use App\Integrations\Sinpres\Contracts\SinpresClientContract;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;
use LogicException;

class SinpresServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        $this->app->bind(SinpresClientContract::class, SinpresClient::class);
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        Http::macro('sinpres', function (): PendingRequest {
            $baseUrl = config('services.sinpres.base_url');
            if (! is_string($baseUrl) || ! filter_var($baseUrl, FILTER_VALIDATE_URL)
                || parse_url($baseUrl, PHP_URL_SCHEME) !== 'https'
                || parse_url($baseUrl, PHP_URL_USER) !== null || parse_url($baseUrl, PHP_URL_PASS) !== null
                || parse_url($baseUrl, PHP_URL_QUERY) !== null || parse_url($baseUrl, PHP_URL_FRAGMENT) !== null
                || ! in_array(parse_url($baseUrl, PHP_URL_PATH), [null, '', '/'], true)) {
                throw new LogicException('Configure a valid HTTPS origin for SINPRES_BASE_URL.');
            }

            return Http::baseUrl(rtrim($baseUrl, '/'))
                ->acceptJson()
                ->connectTimeout((int) config('services.sinpres.connect_timeout', 5))
                ->timeout((int) config('services.sinpres.timeout', 15))
                ->withoutRedirecting();
        });
    }
}
