<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Jobs;

use App\Integrations\WhatsApp\Contracts\WhatsAppSenderContract;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use LogicException;

class SendQuoteWhatsApp implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(
        public readonly string $recipient,
        public readonly string $clientName,
        public readonly string $quoteNumber,
        public readonly string $approvalUrl,
        public readonly string $expiresAt,
        public readonly string $template,
        public readonly string $language,
    ) {
        $this->onConnection('database')->onQueue('whatsapp')->afterCommit();
    }

    /**
     * Execute the job.
     */
    public function handle(WhatsAppSenderContract $sender): void
    {
        if (! config('quotes.whatsapp.enabled') || Carbon::parse($this->expiresAt)->isPast()) {
            throw new LogicException('Quote WhatsApp sending is disabled or the approval link has expired.');
        }

        $sender->sendTemplate($this->recipient, $this->template, $this->language, [
            $this->clientName, $this->quoteNumber, $this->approvalUrl,
        ]);
    }
}
