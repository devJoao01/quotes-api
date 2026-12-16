<?php

declare(strict_types=1);

namespace App\Integrations\WhatsApp\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class VerifyWhatsAppWebhookSignature
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $secret = config('services.whatsapp.app_secret');
        abort_if(! is_string($secret) || trim($secret) === '', 503, __('whatsapp.webhook_not_configured'));

        $signature = $request->header('X-Hub-Signature-256');
        abort_unless(is_string($signature) && preg_match('/^sha256=[a-f0-9]{64}$/D', $signature)
            && hash_equals('sha256='.hash_hmac('sha256', $request->getContent(), $secret), $signature),
            403, __('whatsapp.invalid_signature'));

        return $next($request);
    }
}
