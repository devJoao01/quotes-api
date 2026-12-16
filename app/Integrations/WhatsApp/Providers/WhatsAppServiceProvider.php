<?php

declare(strict_types=1);

namespace App\Integrations\WhatsApp\Providers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;
use LogicException;

class WhatsAppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        Http::macro('whatsapp', function (): PendingRequest {
            $token = config('services.whatsapp.access_token');
            $phoneNumberId = config('services.whatsapp.phone_number_id');
            $version = config('services.whatsapp.graph_version');

            foreach ([$token, $phoneNumberId, $version] as $value) {
                if (! is_string($value) || trim($value) === '') {
                    throw new LogicException('Configure WHATSAPP_ACCESS_TOKEN, WHATSAPP_PHONE_NUMBER_ID and WHATSAPP_GRAPH_VERSION before using WhatsApp.');
                }
            }

            if (! ctype_digit($phoneNumberId) || ! preg_match('/^v[1-9][0-9]*\.[0-9]+$/D', $version)) {
                throw new LogicException('Invalid WhatsApp Phone Number ID or Graph API version configuration.');
            }

            return Http::baseUrl('https://graph.facebook.com/'.$version.'/'.$phoneNumberId)
                ->withToken($token)
                ->acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(15)
                ->withoutRedirecting();
        });
    }
}
