<?php

declare(strict_types=1);

namespace App\Modules\Clients\Repositories\Contracts;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Repositories\ClientRepository;
use Illuminate\Container\Attributes\Bind;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

#[Bind(ClientRepository::class)]
interface ClientRepositoryContract
{
    /**
     * @return LengthAwarePaginator<int, Client>
     */
    public function paginate(int $perPage, int $page, ?string $query, int $userId): LengthAwarePaginator;

    public function findByIdOrFail(int $id): Client;

    public function findByIdForUpdateOrFail(int $id): Client;

    public function hasQuotes(Client $client): bool;

    public function delete(Client $client): void;

    /**
     * @param  array{name?: string, document?: string|null, email?: string|null, phone?: string|null, address?: string|null}  $data
     */
    public function update(Client $client, array $data): Client;

    /**
     * @param  array{name: string, document?: string|null, email?: string|null, phone?: string|null, address?: string|null}  $data
     */
    public function create(User $user, array $data): Client;
}
