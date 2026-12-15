<?php

declare(strict_types=1);

namespace App\Modules\Quotes\Repositories\Contracts;

use App\Modules\Quotes\Models\Quote;

interface QuoteRepositoryContract
{
    /**
     * @param  array{client_id: int, number: string, work_status: string}  $data
     * @param  array{version_number: int, status: string, client_snapshot: array{name: string, document: string|null, email: string|null, phone: string|null, address: string|null}, service_address: string, description: string, total_cents: int, payment_terms: string|null}  $versionData
     * @param  list<array{description: string, position: int}>  $items
     */
    public function create(array $data, array $versionData, array $items): Quote;
}
