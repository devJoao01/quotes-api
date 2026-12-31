<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Services;

use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Repositories\Contracts\QuoteRepositoryContract;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class ClientQuoteQueryService
{
    public function __construct(private readonly QuoteRepositoryContract $quoteRepository) {}

    /**
     * @param  array{per_page?: int|string, page?: int|string}  $filters
     * @return LengthAwarePaginator<int, Quote>
     */
    public function index(int $clientId, array $filters, int $userId): LengthAwarePaginator
    {
        return $this->quoteRepository->paginateForClient(
            $userId,
            $clientId,
            (int) ($filters['per_page'] ?? 15),
            (int) ($filters['page'] ?? 1),
        );
    }
}
