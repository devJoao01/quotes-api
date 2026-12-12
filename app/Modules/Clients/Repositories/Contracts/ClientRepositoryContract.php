<?php

declare(strict_types=1);

namespace App\Modules\Clients\Repositories\Contracts;

use App\Modules\Clients\Models\Client;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface ClientRepositoryContract
{
    /**
     * @return LengthAwarePaginator<int, Client>
     */
    public function paginate(?string $search, int $perPage, int $page): LengthAwarePaginator;

    public function findById(int $id): ?Client;

    /**
     * @param  array{name?: string, document?: string|null, email?: string|null, phone?: string|null, address?: string|null}  $data
     */
    public function update(Client $client, array $data): Client;

    /**
     * @param  array{name: string, document?: string|null, email?: string|null, phone?: string|null, address?: string|null}  $data
     */
    public function create(array $data): Client;
}
