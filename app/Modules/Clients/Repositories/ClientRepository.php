<?php

declare(strict_types=1);

namespace App\Modules\Clients\Repositories;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Repositories\Contracts\ClientRepositoryContract;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class ClientRepository implements ClientRepositoryContract
{
    /**
     * @return LengthAwarePaginator<int, Client>
     */
    public function paginate(int $perPage, int $page, ?string $query, int $userId): LengthAwarePaginator
    {
        return Client::search($query ?? '')
            ->where('user_id', $userId)
            ->query(fn (Builder $query) => $query->ownedBy($userId))
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(perPage: $perPage, page: $page)
            ->appends(['query' => $query]);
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
    public function create(User $user, array $data): Client
    {
        return $user->clients()->create($data);
    }
}
