<?php

declare(strict_types=1);

namespace App\Modules\Clients\Services;

use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Repositories\Contracts\ClientRepositoryContract;

class ClientService
{
    public function __construct(private readonly ClientRepositoryContract $clientRepository) {}

    /**
     * @param  array{name: string, document?: string|null, email?: string|null, phone?: string|null, address?: string|null}  $data
     */
    public function create(array $data): Client
    {
        return $this->clientRepository->create($data);
    }
}
