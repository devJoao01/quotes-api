<?php

declare(strict_types=1);

namespace App\Modules\Clients\Services;

use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Repositories\Contracts\ClientRepositoryContract;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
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

    public function show(int $id): ?Client
    {
        return $this->clientRepository->findById($id);
    }

    /**
     * @param  array{name?: string, document?: string|null, email?: string|null, phone?: string|null, address?: string|null}  $data
     */
    public function update(int $id, array $data): ?Client
    {
        try {
            return DB::transaction(function () use ($id, $data): ?Client {
                $client = $this->clientRepository->findById($id);

                if ($client === null) {
                    return null;
                }

                return $this->clientRepository->update($client, $data);
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'document' => __('validation.unique', ['attribute' => 'CPF/CNPJ']),
            ]);
        }
    }

    public function destroy(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $client = $this->clientRepository->findByIdForUpdate($id);

            if ($client === null) {
                return false;
            }

            if ($this->clientRepository->hasQuotes($client)) {
                throw ValidationException::withMessages([
                    'client' => __('clients.has_quotes'),
                ]);
            }

            $this->clientRepository->delete($client);

            return true;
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
