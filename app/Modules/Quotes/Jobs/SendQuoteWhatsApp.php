<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Jobs;

use App\Integrations\WhatsApp\Contracts\WhatsAppSenderContract;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use LogicException;
use Throwable;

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
        public readonly ?int $quoteVersionId = null,
        public readonly ?string $pdfUrl = null,
        public readonly ?string $materialsPdfUrl = null,
    ) {
        $this->onQueue('whatsapp')->afterCommit();
    }

    /**
     * Execute the job.
     */
    public function handle(WhatsAppSenderContract $sender): void
    {
        Log::info('quotes.whatsapp.processing', $this->logContext());

        if (! config('quotes.whatsapp.enabled') || Carbon::parse($this->expiresAt)->isPast()) {
            throw new LogicException('Quote WhatsApp sending is disabled or the approval link has expired.');
        }

        $parameters = ($this->pdfUrl ?? null) !== null
            ? [$this->clientName, $this->quoteNumber, $this->approvalUrl, $this->pdfUrl]
            : [$this->clientName, $this->quoteNumber, $this->approvalUrl];

        if (($this->materialsPdfUrl ?? null) !== null) {
            if (($this->pdfUrl ?? null) === null) {
                throw new LogicException('The materials template requires both PDF links.');
            }

            $parameters[] = $this->materialsPdfUrl;
        }

        $messageId = $sender->sendTemplate($this->recipient, $this->template, $this->language, $parameters);

        Log::info('quotes.whatsapp.accepted', [...$this->logContext(), 'provider_message_id' => $messageId]);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('quotes.whatsapp.failed', [
            ...$this->logContext(),
            'error_type' => $exception === null ? null : $exception::class,
        ]);
    }

    /** @return array{quote_version_id: int|null, quote_number: string} */
    private function logContext(): array
    {
        return ['quote_version_id' => $this->quoteVersionId ?? null, 'quote_number' => $this->quoteNumber];
    }
}
