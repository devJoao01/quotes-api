<?php

declare(strict_types=1);

namespace App\Integrations\WhatsApp\Adapters;

use App\Integrations\WhatsApp\Contracts\WhatsAppSenderContract;
use App\Integrations\WhatsApp\Exceptions\WhatsAppSendException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

class MetaWhatsAppSender implements WhatsAppSenderContract
{
    /** @param list<string> $bodyParameters */
    public function sendTemplate(string $recipient, string $template, string $language, array $bodyParameters = []): string
    {
        $validator = Validator::make(compact('recipient', 'template', 'language', 'bodyParameters'), [
            'recipient' => ['required', 'string', 'regex:/^[1-9][0-9]{6,14}$/D'],
            'template' => ['required', 'string', 'regex:/^[a-z0-9_]{1,512}$/D'],
            'language' => ['required', 'string'],
            'bodyParameters' => ['present', 'array', 'list'],
        ]);

        if ($validator->fails()) {
            throw new InvalidArgumentException('Invalid WhatsApp template message arguments.');
        }

        if (Validator::make(['parameters' => $bodyParameters], [
            'parameters.*' => ['required', 'string'],
        ])->fails()) {
            throw new InvalidArgumentException('WhatsApp template text parameters must be non-empty strings.');
        }

        $parameters = collect($bodyParameters)
            ->map(fn (string $value): array => ['type' => 'text', 'text' => $value])
            ->all();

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
        if (Validator::make(['id' => $messageId], ['id' => ['required', 'string']])->fails()) {
            throw new WhatsAppSendException($response->status());
        }

        return $messageId;
    }
}
