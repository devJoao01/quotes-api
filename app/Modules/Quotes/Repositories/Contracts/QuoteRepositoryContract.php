<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Repositories\Contracts;

use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Repositories\QuoteRepository;
use Illuminate\Container\Attributes\Bind;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

#[Bind(QuoteRepository::class)]
interface QuoteRepositoryContract
{
    /** @return LengthAwarePaginator<int, Quote> */
    public function paginate(int $perPage, int $page, ?string $query = null): LengthAwarePaginator;

    public function loadDetails(Quote $quote): Quote;

    /**
     * @param  array{client_id: int, number: string, work_status: string}  $data
     * @param  array{version_number: int, status: string, client_snapshot: array{name: string, document: string|null, email: string|null, phone: string|null, address: string|null}, service_address: string, description: string, total_cents: int, payment_terms: string|null}  $versionData
     * @param  list<array{description: string, position: int}>  $items
     */
    public function create(array $data, array $versionData, array $items): Quote;
}
