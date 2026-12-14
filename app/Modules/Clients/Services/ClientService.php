<?php

declare(strict_types=1);

namespace App\Modules\Clients\Services;

use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Repositories\Contracts\ClientRepositoryContract;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ClientService
{
    public function __construct(private readonly ClientRepositoryContract $clientRepository) {}

    /**
     * @param  array{search?: string|null, per_page?: int|string, page?: int|string}  $filters
     * @return LengthAwarePaginator<int, Client>
     */
    public function index(array $filters): LengthAwarePaginator
    {
        return $this->clientRepository->paginate(
            $filters['search'] ?? null,
            (int) ($filters['per_page'] ?? 15),
            (int) ($filters['page'] ?? 1),
        );
    }

    /**
     * @param  array{per_page?: int|string, page?: int|string}  $filters
     * @return LengthAwarePaginator<int, Quote>
     */
    public function quotes(Client $client, array $filters): LengthAwarePaginator
    {
        return $this->clientRepository->paginateQuotes(
            $client,
            (int) ($filters['per_page'] ?? 15),
            (int) ($filters['page'] ?? 1),
        );
    }

    public function show(int $id): Client
    {
        return $this->clientRepository->findByIdOrFail($id);
    }

    /**
     * @param  array{name?: string, document?: string|null, email?: string|null, phone?: string|null, address?: string|null}  $data
     */
    public function update(int $id, array $data): Client
    {
        return DB::transaction(function () use ($id, $data): Client {
            $client = $this->clientRepository->findByIdOrFail($id);

            return $this->clientRepository->update($client, $data);
        });
    }

    public function destroy(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $client = $this->clientRepository->findByIdForUpdateOrFail($id);

            if ($this->clientRepository->hasQuotes($client)) {
                throw ValidationException::withMessages([
                    'client' => __('clients.has_quotes'),
                ]);
            }

            $this->clientRepository->delete($client);
        });
    }

    /**
     * @param  array{name: string, document?: string|null, email?: string|null, phone?: string|null, address?: string|null}  $data
     */
    public function create(array $data): Client
    {
        return $this->clientRepository->create($data);
    }
}
