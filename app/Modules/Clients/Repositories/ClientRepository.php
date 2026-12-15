<?php

declare(strict_types=1);

namespace App\Modules\Clients\Repositories;

use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Repositories\Contracts\ClientRepositoryContract;
use App\Modules\Quotes\Models\Quote;
use App\Rules\BrazilianDocument;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class ClientRepository implements ClientRepositoryContract
{
    /**
     * @return LengthAwarePaginator<int, Client>
     */
    public function paginate(?string $search, int $perPage, int $page): LengthAwarePaginator
    {
        $query = Client::query();

        if ($search !== null && $search !== '') {
            $searchPattern = $this->searchPattern($search);
            $normalizedDocumentSearch = BrazilianDocument::normalize($search) ?? $search;
            $documentSearchPattern = $this->searchPattern($normalizedDocumentSearch);

            $query->where(function (Builder $searchQuery) use ($searchPattern, $documentSearchPattern): void {
                $searchQuery->whereLike('name', $searchPattern)
                    ->orWhereLike('email', $searchPattern)
                    ->orWhereLike('document', $searchPattern);

                if ($documentSearchPattern !== $searchPattern) {
                    $searchQuery->orWhereLike('document', $documentSearchPattern);
                }
            });
        }

        return $query->orderBy('name')
            ->orderBy('id')
            ->paginate(perPage: $perPage, page: $page);
    }

    /** @return LengthAwarePaginator<int, Quote> */
    public function paginateQuotes(Client $client, int $perPage, int $page): LengthAwarePaginator
    {
        return $client->quotes()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(perPage: $perPage, page: $page);
    }

    public function findByIdOrFail(int $id): Client
    {
        return Client::query()->findOrFail($id);
    }

    public function findByIdForUpdateOrFail(int $id): Client
    {
        return Client::query()
            ->lockForUpdate()
            ->findOrFail($id);
    }

    public function hasQuotes(Client $client): bool
    {
        return $client->quotes()->exists();
    }

    public function delete(Client $client): void
    {
        $client->delete();
    }

    /**
     * @param  array{name?: string, document?: string|null, email?: string|null, phone?: string|null, address?: string|null}  $data
     */
    public function update(Client $client, array $data): Client
    {
        $client->update($data);

        return $client->refresh();
    }

    /**
     * @param  array{name: string, document?: string|null, email?: string|null, phone?: string|null, address?: string|null}  $data
     */
    public function create(array $data): Client
    {
        return Client::query()->create($data);
    }

    private function searchPattern(string $search): string
    {
        $escapedSearch = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);

        return '%'.$escapedSearch.'%';
    }
}
