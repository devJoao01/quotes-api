<?php

declare(strict_types=1);

namespace App\Integrations\WhatsApp\Adapters;

use App\Integrations\WhatsApp\Contracts\WhatsAppSenderContract;
use App\Integrations\WhatsApp\Exceptions\WhatsAppSendException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

class MetaWhatsAppSender implements WhatsAppSenderContract
{
    /** @param list<string> $bodyParameters */
    public function sendTemplate(string $recipient, string $template, string $language, array $bodyParameters = []): string
    {
        if (! preg_match('/^[1-9][0-9]{6,14}$/D', $recipient)
            || ! preg_match('/^[a-z0-9_]{1,512}$/D', $template) || trim($language) === ''
            || ! array_is_list($bodyParameters)) {
            throw new InvalidArgumentException('Invalid WhatsApp template message arguments.');
        }

        $parameters = [];
        foreach ($bodyParameters as $value) {
            if (! is_string($value) || trim($value) === '') {
                throw new InvalidArgumentException('WhatsApp template text parameters must be non-empty strings.');
            }
            $parameters[] = ['type' => 'text', 'text' => $value];
        }

        $templateData = ['name' => $template, 'language' => ['code' => $language]];
        if ($parameters !== []) {
            $templateData['components'] = [['type' => 'body', 'parameters' => $parameters]];
        }

        try {
            $response = Http::whatsapp()->post('messages', [
                'messaging_product' => 'whatsapp',
                'recipient_type' => 'individual',
                'to' => $recipient,
                'type' => 'template',
                'template' => $templateData,
            ]);
        } catch (ConnectionException) {
            throw new WhatsAppSendException;
        }

        if (! $response->successful()) {
            $errorCode = $response->json('error.code');
            throw new WhatsAppSendException($response->status(), is_int($errorCode) ? $errorCode : null);
        }

        $messageId = $response->json('messages.0.id');
        if (! is_string($messageId) || trim($messageId) === '') {
            throw new WhatsAppSendException($response->status());
        }

        return $messageId;
    }
}
