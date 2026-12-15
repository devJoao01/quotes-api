<?php

declare(strict_types=1);

namespace App\Modules\Clients\Repositories;

use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Repositories\Contracts\ClientRepositoryContract;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class ClientRepository implements ClientRepositoryContract
{
    /**
     * @return LengthAwarePaginator<int, Client>
     */
    public function paginate(int $perPage, int $page, ?string $query = null): LengthAwarePaginator
    {
        return Client::search($query ?? '')
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(perPage: $perPage, page: $page)
            ->appends(['query' => $query]);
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
}
