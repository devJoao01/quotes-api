<?php

declare(strict_types=1);

namespace App\Modules\Clients\Repositories\Contracts;

use App\Modules\Clients\Models\Client;

interface ClientRepositoryContract
{
    /**
     * @param  array{name: string, document?: string|null, email?: string|null, phone?: string|null, address?: string|null}  $data
     */
    public function create(array $data): Client;
}
