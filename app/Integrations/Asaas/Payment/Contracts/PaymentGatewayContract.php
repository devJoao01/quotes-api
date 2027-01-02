<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Payment\Contracts;

interface PaymentGatewayContract
{
    /**
     * @param  array{customer_external_id: string, amount_cents: int, due_date: string, external_reference: string, description?: string|null}  $data
     * @return array{external_id: string, customer_external_id: string, external_reference: string|null, amount_cents: int, due_date: string, description: string|null, billing_type: string, payment_status: string, invoice_url: string|null, deleted: bool}
     */
    public function create(array $data): array;

    /** @return array{external_id: string, customer_external_id: string, external_reference: string|null, amount_cents: int, due_date: string, description: string|null, billing_type: string, payment_status: string, invoice_url: string|null, deleted: bool}|null */
    public function find(string $externalId): ?array;

    /** @return array{external_id: string, customer_external_id: string, external_reference: string|null, amount_cents: int, due_date: string, description: string|null, billing_type: string, payment_status: string, invoice_url: string|null, deleted: bool}|null */
    public function findByReference(string $reference): ?array;

    /** @return array{encoded_image: string, payload: string, expires_at: string} */
    public function pixQrCode(string $externalId): array;
}
