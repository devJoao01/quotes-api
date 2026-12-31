<?php

declare(strict_types=1);

namespace App\Modules\Clients\Services;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Repositories\Contracts\ClientRepositoryContract;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ClientService
{
    public function __construct(private readonly ClientRepositoryContract $clientRepository) {}

    /**
     * @param  array{query?: string|null, per_page?: int|string, page?: int|string}  $filters
     * @return LengthAwarePaginator<int, Client>
     */
    public function index(array $filters, int $userId): LengthAwarePaginator
    {
        return $this->clientRepository->paginate(
            (int) ($filters['per_page'] ?? 15),
            (int) ($filters['page'] ?? 1),
            $filters['query'] ?? null,
            $userId,
        );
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

            if ($client->asaasCustomers()->exists()) {
                throw ValidationException::withMessages(['client' => __('clients.has_asaas_customers')]);
            }

            $this->clientRepository->delete($client);
        });
    }

    /**
     * @param  array{name: string, document?: string|null, email?: string|null, phone?: string|null, address?: string|null}  $data
     */
    public function create(User $user, array $data): Client
    {
        return $this->clientRepository->create($user, $data);
    }
}
