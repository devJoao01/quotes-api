<?php

declare(strict_types=1);

namespace App\Integrations\WhatsApp\Providers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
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

            $configuration = [
                'access_token' => $token,
                'phone_number_id' => $phoneNumberId,
                'graph_version' => $version,
            ];

            if (Validator::make($configuration, [
                'access_token' => ['required', 'string'],
                'phone_number_id' => ['required', 'string'],
                'graph_version' => ['required', 'string'],
            ])->fails()) {
                throw new LogicException('Configure WHATSAPP_ACCESS_TOKEN, WHATSAPP_PHONE_NUMBER_ID and WHATSAPP_GRAPH_VERSION before using WhatsApp.');
            }

            if (Validator::make($configuration, [
                'phone_number_id' => ['regex:/^[0-9]+$/D'],
                'graph_version' => ['regex:/^v[1-9][0-9]*\.[0-9]+$/D'],
            ])->fails()) {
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
