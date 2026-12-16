<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Repositories\Contracts;

use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteMaterial;
use App\Modules\Quotes\Models\QuoteVersion;
use App\Modules\Quotes\Repositories\QuoteRepository;
use Illuminate\Container\Attributes\Bind;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

#[Bind(QuoteRepository::class)]
interface QuoteRepositoryContract
{
    /** @return LengthAwarePaginator<int, Quote> */
    public function paginate(int $perPage, int $page, ?string $query = null): LengthAwarePaginator;

    /** @return LengthAwarePaginator<int, Quote> */
    public function paginateForClient(int $clientId, int $perPage, int $page): LengthAwarePaginator;

    public function loadDetails(Quote $quote): Quote;

    public function lockForUpdate(Quote $quote): Quote;

    public function latestVersionForUpdate(Quote $quote): ?QuoteVersion;

    public function latestVersionWithItems(Quote $quote): ?QuoteVersion;

    /** @return Collection<int, QuoteMaterial> */
    public function materials(Quote $quote): Collection;

    public function markAsSent(Quote $quote, QuoteVersion $version): void;

    public function findSentVersionWithItems(Quote $quote, int $versionId): ?QuoteVersion;

    public function findPublishedVersionWithItems(Quote $quote, int $versionId): ?QuoteVersion;

    public function recordDecision(Quote $quote, QuoteVersion $version, string $decision, ?string $feedback): QuoteVersion;

    public function loadDeletionDetails(Quote $quote): Quote;

    public function delete(Quote $quote): void;

    /**
     * @param  array<string, mixed>  $data
     * @param  list<array{description: string, position: int}>|null  $items
     */
    public function updateDraft(Quote $quote, QuoteVersion $version, array $data, ?array $items): Quote;

    /**
     * @param  array{client_id: int, number: string, work_status: string}  $data
     * @param  array{version_number: int, status: string, client_snapshot: array{name: string, document: string|null, email: string|null, phone: string|null, address: string|null}, service_address: string, description: string, total_cents: int, payment_terms: string|null}  $versionData
     * @param  list<array{description: string, position: int}>  $items
     */
    public function create(array $data, array $versionData, array $items): Quote;
}
