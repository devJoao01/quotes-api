<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Services;

use App\Modules\Clients\Repositories\Contracts\ClientRepositoryContract;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Repositories\Contracts\QuoteRepositoryContract;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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

    /**
     * @param  array{client_id: int|string, service_address: string, description: string, total_cents: int|string, payment_terms?: string|null, items?: list<array{description: string}>}  $data
     */
    public function create(array $data): Quote
    {
        return DB::transaction(function () use ($data): Quote {
            $client = $this->clientRepository->findByIdForUpdateOrFail((int) $data['client_id']);
            $items = [];

            foreach ($data['items'] ?? [] as $position => $item) {
                $items[] = ['description' => $item['description'], 'position' => $position];
            }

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
                $items,
            );
        });
    }
}
