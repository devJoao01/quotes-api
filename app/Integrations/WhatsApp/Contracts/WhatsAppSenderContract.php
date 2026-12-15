<?php

declare(strict_types=1);

namespace App\Integrations\WhatsApp\Contracts;

use App\Integrations\WhatsApp\Adapters\MetaWhatsAppSender;
use Illuminate\Container\Attributes\Bind;

#[Bind(MetaWhatsAppSender::class)]
interface WhatsAppSenderContract
{
    /**
     * @param  list<string>  $bodyParameters  Positional text parameters in the approved template order.
     * @return string Provider identifier for an accepted message, not proof of delivery.
     */
    public function sendTemplate(string $recipient, string $template, string $language, array $bodyParameters = []): string;
}
