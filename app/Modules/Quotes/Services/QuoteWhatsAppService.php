<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Services;

use App\Modules\Quotes\Jobs\SendQuoteWhatsApp;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteVersion;
use App\Rules\BrazilianPhone;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Propaganistas\LaravelPhone\PhoneNumber;

class QuoteWhatsAppService
{
    public function queue(Quote $quote, QuoteVersion $version, string $approvalUrl, string $pdfUrl, string $expiresAt, ?string $materialsPdfUrl = null): void
    {
        if (! config('quotes.whatsapp.enabled')) {
            throw ValidationException::withMessages(['send_whatsapp' => __('quotes.whatsapp_disabled')]);
        }

        $template = config($materialsPdfUrl === null ? 'quotes.whatsapp.pdf_template' : 'quotes.whatsapp.materials_template');
        if (! is_string($template) || trim($template) === '') {
            throw ValidationException::withMessages(['send_whatsapp' => __($materialsPdfUrl === null
                ? 'quotes.whatsapp_pdf_template_required' : 'quotes.whatsapp_materials_template_required')]);
        }

        if (parse_url($approvalUrl, PHP_URL_SCHEME) !== 'https'
            || in_array(parse_url($approvalUrl, PHP_URL_HOST), ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            throw ValidationException::withMessages(['send_whatsapp' => __('quotes.whatsapp_public_link_required')]);
        }

        $snapshot = Validator::make($version->client_snapshot, [
            'name' => ['required', 'string'],
            'phone' => ['bail', 'required', 'string', new BrazilianPhone],
        ], attributes: ['name' => 'nome do cliente', 'phone' => 'telefone do cliente'])->validate();

        SendQuoteWhatsApp::dispatch(
            ltrim((new PhoneNumber('+55'.$snapshot['phone'], 'BR'))->formatE164(), '+'),
            $snapshot['name'],
            $quote->number,
            $approvalUrl,
            $expiresAt,
            $template,
            config('quotes.whatsapp.language'),
            $version->getKey(),
            $pdfUrl,
            $materialsPdfUrl,
        );
    }
}
