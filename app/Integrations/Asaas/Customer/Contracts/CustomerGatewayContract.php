<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Customer\Contracts;

interface CustomerGatewayContract
{
    /**
     * @param  array{name: string, document: string, external_reference: string, email?: string|null, phone?: string|null, address?: string|null, address_number?: string|null, complement?: string|null, district?: string|null, postal_code?: string|null, notification_disabled?: bool}  $data
     * @return array{external_id: string, name: string, document: string, email: string|null, phone: string|null, external_reference: string|null, deleted: bool}
     */
    public function create(array $data): array;

    /** @return array{external_id: string, name: string, document: string, email: string|null, phone: string|null, external_reference: string|null, deleted: bool}|null */
    public function find(string $externalId): ?array;

    /** @return array{status: 'not_found'|'found'|'ambiguous', customer: array{external_id: string, name: string, document: string, email: string|null, phone: string|null, external_reference: string|null, deleted: bool}|null} */
    public function findByDocument(string $document): array;
}
