<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Services;

use App\Modules\Clients\Repositories\Contracts\ClientRepositoryContract;
use App\Modules\Quotes\Jobs\SendQuoteWhatsApp;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteVersion;
use App\Modules\Quotes\Repositories\Contracts\QuoteRepositoryContract;
use App\Rules\BrazilianPhone;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as PdfDocument;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Propaganistas\LaravelPhone\PhoneNumber;

class QuoteService
{
    public function __construct(
        private readonly QuoteRepositoryContract $quoteRepository,
        private readonly ClientRepositoryContract $clientRepository,
    ) {}

    /**
     * @param  array{query?: string|null, per_page?: int|string, page?: int|string}  $filters
     * @return LengthAwarePaginator<int, Quote>
     */
    public function index(array $filters): LengthAwarePaginator
    {
        return $this->quoteRepository->paginate(
            (int) ($filters['per_page'] ?? 15),
            (int) ($filters['page'] ?? 1),
            $filters['query'] ?? null,
        );
    }

    public function show(Quote $quote): Quote
    {
        return $this->quoteRepository->loadDetails($quote);
    }

    /** @return array{approval_url: string, pdf_url: string, expires_at: string, whatsapp_queued: bool} */
    public function send(Quote $quote, bool $sendWhatsApp = false): array
    {
        return DB::transaction(function () use ($quote, $sendWhatsApp): array {
            $quote = $this->quoteRepository->lockForUpdate($quote);
            $version = $this->quoteRepository->latestVersionForUpdate($quote);

            if ($quote->work_status !== 'open' || $quote->approved_version_id !== null
                || $quote->completed_at !== null || $quote->cancellation_exists
                || $version === null || $version->status !== 'draft'
                || $version->sent_at !== null || $version->approved_at !== null
                || $version->approval_token_hash !== null || $version->fiscal_invoices_exists) {
                throw ValidationException::withMessages(['quote' => __('quotes.not_sendable')]);
            }

            $expiresAt = now()->addMinutes((int) config('quotes.approval_link_ttl_minutes'));
            $parameters = ['quote' => $quote->getKey(), 'version' => $version->getKey()];
            $approvalUrl = URL::temporarySignedRoute('quotes.approval', $expiresAt, $parameters);
            $pdfUrl = URL::temporarySignedRoute('quotes.shared-pdf', $expiresAt, $parameters);

            $this->quoteRepository->markAsSent($quote, $version);

            if ($sendWhatsApp) {
                $this->queueWhatsApp($quote, $version, $approvalUrl, $pdfUrl, $expiresAt->toIso8601String());
            }

            return [
                'approval_url' => $approvalUrl,
                'pdf_url' => $pdfUrl,
                'expires_at' => $expiresAt->toIso8601String(),
                'whatsapp_queued' => $sendWhatsApp,
            ];
        });
    }

    private function queueWhatsApp(Quote $quote, QuoteVersion $version, string $approvalUrl, string $pdfUrl, string $expiresAt): void
    {
        if (! config('quotes.whatsapp.enabled')) {
            throw ValidationException::withMessages(['send_whatsapp' => __('quotes.whatsapp_disabled')]);
        }

        $template = config('quotes.whatsapp.pdf_template');
        if (! is_string($template) || trim($template) === '') {
            throw ValidationException::withMessages(['send_whatsapp' => __('quotes.whatsapp_pdf_template_required')]);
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
        );
    }

    public function approval(Quote $quote, int $versionId): QuoteVersion
    {
        $version = $this->quoteRepository->findSentVersionWithItems($quote, $versionId);

        if ($quote->work_status !== 'open' || $quote->approved_version_id !== null
            || $quote->completed_at !== null || $quote->cancellation_exists || $version === null) {
            throw (new ModelNotFoundException)->setModel(Quote::class, [$quote->getKey()]);
        }

        return $version;
    }

    /** @param array{version: int|string, decision: string, feedback?: string|null} $data */
    public function decide(Quote $quote, array $data): QuoteVersion
    {
        return DB::transaction(function () use ($quote, $data): QuoteVersion {
            $quote = $this->quoteRepository->lockForUpdate($quote);
            $version = $this->quoteRepository->latestVersionForUpdate($quote);

            if ($quote->work_status !== 'open' || $quote->approved_version_id !== null
                || $quote->completed_at !== null || $quote->cancellation_exists
                || $version === null || $version->getKey() !== (int) $data['version']
                || $version->status !== 'sent' || $version->sent_at === null
                || $version->approved_at !== null || $version->fiscal_invoices_exists) {
                throw ValidationException::withMessages(['quote' => __('quotes.not_decidable')]);
            }

            return $this->quoteRepository->recordDecision($quote, $version, $data['decision'], $data['feedback'] ?? null);
        });
    }

    public function pdf(Quote $quote): PdfDocument
    {
        $version = $this->quoteRepository->latestVersionWithItems($quote);

        if ($version === null) {
            throw ValidationException::withMessages(['quote' => __('quotes.no_version_for_pdf')]);
        }

        return Pdf::loadView('quotes.pdf', ['quote' => $quote, 'version' => $version]);
    }

    public function materialsPdf(Quote $quote): PdfDocument
    {
        return Pdf::loadView('quotes.materials', [
            'quote' => $quote,
            'materials' => $this->quoteRepository->materials($quote),
        ]);
    }

    public function sharedPdf(Quote $quote, int $versionId): PdfDocument
    {
        $version = $this->quoteRepository->findPublishedVersionWithItems($quote, $versionId);

        if ($quote->cancellation_exists || $version === null) {
            throw (new ModelNotFoundException)->setModel(Quote::class, [$quote->getKey()]);
        }

        return Pdf::loadView('quotes.pdf', ['quote' => $quote, 'version' => $version]);
    }

    public function destroy(Quote $quote): void
    {
        DB::transaction(function () use ($quote): void {
            $quote = $this->quoteRepository->lockForUpdate($quote);
            $quote = $this->quoteRepository->loadDeletionDetails($quote);
            $version = $quote->versions->first();

            if ($quote->work_status !== 'open' || $quote->approved_version_id !== null
                || $quote->completed_at !== null || $quote->cancellation_exists
                || $quote->materials_exists || $quote->receipts_exists || $quote->expenses_exists
                || $quote->versions->count() !== 1 || $version->version_number !== 1
                || $version->status !== 'draft' || $version->sent_at !== null
                || $version->approved_at !== null || $version->approval_token_hash !== null
                || $version->client_feedback !== null || $version->fiscal_invoices_exists) {
                throw ValidationException::withMessages(['quote' => __('quotes.not_deletable')]);
            }

            $this->quoteRepository->delete($quote);
        });
    }

    /** @param array<string, mixed> $data */
    public function update(Quote $quote, array $data): Quote
    {
        return DB::transaction(function () use ($quote, $data): Quote {
            $quote = $this->quoteRepository->lockForUpdate($quote);
            $version = $this->quoteRepository->latestVersionForUpdate($quote);

            if ($quote->work_status !== 'open' || $quote->approved_version_id !== null
                || $quote->completed_at !== null || $quote->cancellation_exists
                || $version === null || $version->status !== 'draft'
                || $version->sent_at !== null || $version->approved_at !== null
                || $version->approval_token_hash !== null || $version->fiscal_invoices_exists) {
                throw ValidationException::withMessages(['quote' => __('quotes.not_editable')]);
            }

            return $this->quoteRepository->updateDraft(
                $quote,
                $version,
                Arr::only($data, ['service_address', 'description', 'total_cents', 'payment_terms']),
                array_key_exists('items', $data) ? $this->prepareItems($data['items']) : null,
            );
        });
    }

    /**
     * @param  array{client_id: int|string, service_address: string, description: string, total_cents: int|string, payment_terms?: string|null, items?: list<array{description: string}>}  $data
     */
    public function create(array $data): Quote
    {
        return DB::transaction(function () use ($data): Quote {
            $client = $this->clientRepository->findByIdForUpdateOrFail((int) $data['client_id']);

            return $this->quoteRepository->create(
                ['client_id' => $client->getKey(), 'number' => 'QUO-'.Str::ulid(), 'work_status' => 'open'],
                [
                    'version_number' => 1,
                    'status' => 'draft',
                    'client_snapshot' => $client->only(['name', 'document', 'email', 'phone', 'address']),
                    'service_address' => $data['service_address'],
                    'description' => $data['description'],
                    'total_cents' => (int) $data['total_cents'],
                    'payment_terms' => $data['payment_terms'] ?? null,
                ],
                $this->prepareItems($data['items'] ?? []),
            );
        });
    }

    /**
     * @param  list<array{description: string}>  $items
     * @return list<array{description: string, position: int}>
     */
    private function prepareItems(array $items): array
    {
        $prepared = [];

        foreach ($items as $position => $item) {
            $prepared[] = ['description' => $item['description'], 'position' => $position];
        }

        return $prepared;
    }
}
