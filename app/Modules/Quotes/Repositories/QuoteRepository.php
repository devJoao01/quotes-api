<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Repositories;

use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteVersion;
use App\Modules\Quotes\Repositories\Contracts\QuoteRepositoryContract;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

class QuoteRepository implements QuoteRepositoryContract
{
    /** @return LengthAwarePaginator<int, Quote> */
    public function paginateForClient(int $userId, int $clientId, int $perPage, int $page): LengthAwarePaginator
    {
        return Quote::query()
            ->whereHas('client', fn (Builder $clients) => $clients->where('user_id', $userId))
            ->where('client_id', $clientId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(perPage: $perPage, page: $page);
    }

    public function lockForUpdate(Quote $quote): Quote
    {
        return $quote->refreshForUpdate()->loadExists(['cancellation', 'materials']);
    }

    public function latestVersionForUpdate(Quote $quote): ?QuoteVersion
    {
        return $quote->versions()->withExists('fiscalInvoices')
            ->orderByDesc('version_number')->lockForUpdate()->first();
    }

    public function loadDeletionDetails(Quote $quote): Quote
    {
        $quote->loadExists(['materials', 'receipts', 'expenses']);
        $quote->setRelation('versions', $quote->versions()->withExists('fiscalInvoices')
            ->orderBy('id')->lockForUpdate()->get());

        return $quote;
    }

    public function markAsSent(Quote $quote, QuoteVersion $version): void
    {
        $version->update(['status' => 'sent', 'sent_at' => now()]);
        $quote->touch();
    }

    public function findSentVersionWithItems(Quote $quote, int $versionId): ?QuoteVersion
    {
        $quote->loadExists('cancellation');

        return $quote->versions()->whereKey($versionId)->where('status', 'sent')
            ->with(['items' => function (HasMany $items): void {
                $items->orderBy('position')->orderBy('id');
            }])->first();
    }

    public function findPublishedVersionWithItems(Quote $quote, int $versionId): ?QuoteVersion
    {
        $quote->loadExists('cancellation');

        return $quote->versions()->whereKey($versionId)->whereNotNull('sent_at')
            ->whereIn('status', ['sent', 'approved', 'rejected'])
            ->with(['items' => function (HasMany $items): void {
                $items->orderBy('position')->orderBy('id');
            }])->first();
    }

    public function recordDecision(Quote $quote, QuoteVersion $version, string $decision, ?string $feedback): QuoteVersion
    {
        $version->update([
            'status' => $decision,
            'client_feedback' => $feedback,
            'approved_at' => $decision === 'approved' ? now() : null,
        ]);
        $quote->fill(['approved_version_id' => $decision === 'approved' ? $version->getKey() : null])->touch();

        return $version->load(['items' => function (HasMany $items): void {
            $items->orderBy('position')->orderBy('id');
        }]);
    }

    public function latestVersionWithItems(Quote $quote): ?QuoteVersion
    {
        return $quote->versions()->with(['items' => function (HasMany $items): void {
            $items->orderBy('position')->orderBy('id');
        }])->orderByDesc('version_number')->first();
    }

    public function delete(Quote $quote): void
    {
        foreach ($quote->versions as $version) {
            $version->items()->delete();
            $version->delete();
        }

        $quote->delete();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array{description: string, position: int}>|null  $items
     */
    public function updateDraft(Quote $quote, QuoteVersion $version, array $data, ?array $items): Quote
    {
        if ($data === [] && $items === null) {
            return $this->loadDetails($quote);
        }

        $version->fill($data)->touch();

        if ($items !== null) {
            $version->items()->delete();
            $version->items()->createMany($items);
        }

        $quote->touch();

        return $this->loadDetails($quote);
    }

    /** @return LengthAwarePaginator<int, Quote> */
    public function paginate(int $userId, int $perPage, int $page, ?string $query = null): LengthAwarePaginator
    {
        return Quote::search($query ?? '')
            ->query(fn (Builder $quotes) => $quotes->whereHas('client', fn (Builder $clients) => $clients->where('user_id', $userId)))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(perPage: $perPage, page: $page)
            ->appends(['query' => $query]);
    }

    /**
     * @param  array{client_id: int, number: string, work_status: string}  $data
     * @param  array{version_number: int, status: string, client_snapshot: array{name: string, document: string|null, email: string|null, phone: string|null, address: string|null}, service_address: string, description: string, total_cents: int, payment_terms: string|null}  $versionData
     * @param  list<array{description: string, position: int}>  $items
     */
    public function create(array $data, array $versionData, array $items): Quote
    {
        $quote = Quote::query()->create($data);
        $version = $quote->versions()->create($versionData);
        $version->items()->createMany($items);

        return $this->loadDetails($quote);
    }

    public function loadDetails(Quote $quote): Quote
    {
        return $quote->load([
            'versions' => function (HasMany $versions): void {
                $versions->orderBy('version_number')->orderBy('id');
            },
            'versions.items' => function (HasMany $items): void {
                $items->orderBy('position')->orderBy('id');
            },
        ]);
    }
}
