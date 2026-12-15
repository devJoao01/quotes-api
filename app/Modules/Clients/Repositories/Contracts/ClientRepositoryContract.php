<?php

declare(strict_types=1);

namespace App\Modules\Clients\Repositories\Contracts;

use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Repositories\ClientRepository;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Container\Attributes\Bind;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

#[Bind(ClientRepository::class)]
interface ClientRepositoryContract
{
    /**
     * @return LengthAwarePaginator<int, Client>
     */
    public function paginate(int $perPage, int $page, ?string $query = null): LengthAwarePaginator;

    /** @return LengthAwarePaginator<int, Quote> */
    public function paginateQuotes(Client $client, int $perPage, int $page): LengthAwarePaginator;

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
    public function create(array $data): Client;
}
