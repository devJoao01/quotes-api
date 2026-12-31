<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Payment\Adapters;

use App\Integrations\Asaas\Exceptions\AsaasRequestException;
use App\Integrations\Asaas\Payment\Contracts\PaymentGatewayContract;
use App\Integrations\Asaas\Services\AsaasHttpClient;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

class AsaasPaymentAdapter implements PaymentGatewayContract
{
    public function __construct(private readonly AsaasHttpClient $client) {}

    public function create(array $data): array
    {
        $validator = Validator::make($data, [
            'customer_external_id' => ['required', 'string', 'regex:/^cus_[a-zA-Z0-9]+$/D'],
            'amount_cents' => ['required', 'integer:strict', 'between:1,999999999999'],
            'due_date' => ['required', 'string', 'date_format:Y-m-d'],
            'external_reference' => ['required', 'string', 'uuid'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);
        if ($validator->fails()) {
            throw new InvalidArgumentException('Invalid Pix payment data for the payment gateway.');
        }
        $data = $validator->validated();
        $response = $this->client->post('payments', 'create_payment', [
            'customer' => $data['customer_external_id'],
            'billingType' => 'PIX',
            'value' => $data['amount_cents'] / 100,
            'dueDate' => $data['due_date'],
            'externalReference' => $data['external_reference'],
            ...Arr::whereNotNull(['description' => $data['description'] ?? null]),
        ]);
        $payment = $this->formatPayment($response, 'create_payment', true);
        if ($payment['customer_external_id'] !== $data['customer_external_id']
            || $payment['amount_cents'] !== $data['amount_cents']
            || $payment['due_date'] !== $data['due_date']
            || $payment['external_reference'] !== $data['external_reference']
            || $payment['deleted']) {
            throw new AsaasRequestException('create_payment', 'invalid_response', $response->status(), outcomeUnknown: true);
        }

        return $payment;
    }

    public function find(string $externalId): ?array
    {
        $this->validateId($externalId);
        $response = $this->client->get('payments/'.$externalId, 'find_payment', allowNotFound: true);
        if ($response->notFound()) {
            return null;
        }
        $payment = $this->formatPayment($response, 'find_payment', false);
        if ($payment['external_id'] !== $externalId) {
            throw new AsaasRequestException('find_payment', 'invalid_response', $response->status());
        }

        return $payment;
    }

    public function findByReference(string $reference): ?array
    {
        if (Validator::make(['reference' => $reference], [
            'reference' => ['required', 'string', 'uuid'],
        ])->fails()) {
            throw new InvalidArgumentException('Invalid payment reference for the payment gateway.');
        }

        $operation = 'find_payment_by_reference';
        $response = $this->client->get('payments', $operation, query: [
            'externalReference' => $reference,
            'limit' => 2,
        ]);
        $data = $response->json();
        $validator = Validator::make(['result' => $data], [
            'result' => ['required', 'array'],
            'result.object' => ['required', 'string', 'in:list'],
            'result.data' => ['present', 'array', 'list', 'max:1'],
            'result.data.*' => ['required', 'array'],
            'result.hasMore' => ['required', 'boolean:strict'],
            'result.totalCount' => ['required', 'integer:strict', 'between:0,1'],
            'result.limit' => ['required', 'integer:strict', 'between:1,2'],
            'result.offset' => ['required', 'integer:strict', 'in:0'],
        ]);
        if ($validator->fails() || $data['hasMore'] !== false || count($data['data']) !== $data['totalCount']) {
            throw new AsaasRequestException($operation, 'invalid_response', $response->status());
        }
        if ($data['data'] === []) {
            return null;
        }

        $payment = $this->formatPayment($response, $operation, false, $data['data'][0]);
        if ($payment['external_reference'] !== $reference) {
            throw new AsaasRequestException($operation, 'invalid_response', $response->status());
        }

        return $payment;
    }

    public function pixQrCode(string $externalId): array
    {
        $this->validateId($externalId);
        $response = $this->client->get('payments/'.$externalId.'/pixQrCode', 'pix_qr_code');
        $validator = Validator::make(['qr' => $response->json()], [
            'qr' => ['required', 'array'],
            'qr.encodedImage' => ['required', 'string', 'base64', 'max:1048576'],
            'qr.payload' => ['required', 'string', 'max:2048'],
            'qr.expirationDate' => ['required', 'string', 'date'],
        ]);
        if ($validator->fails()) {
            throw new AsaasRequestException('pix_qr_code', 'invalid_response', $response->status());
        }
        $data = $validator->validated()['qr'];

        return ['encoded_image' => $data['encodedImage'], 'payload' => $data['payload'], 'expires_at' => $data['expirationDate']];
    }

    private function validateId(string $externalId): void
    {
        $validator = Validator::make(['id' => $externalId], [
            'id' => ['required', 'string', 'regex:/^pay_[a-zA-Z0-9_]+$/D', 'max:255'],
        ]);
        if ($validator->fails()) {
            throw new InvalidArgumentException('Invalid payment identifier for the payment gateway.');
        }
    }

    /** @return array{external_id: string, customer_external_id: string, external_reference: string|null, amount_cents: int, due_date: string, description: string|null, billing_type: string, payment_status: string, invoice_url: string|null, deleted: bool} */
    private function formatPayment(Response $response, string $operation, bool $creating, mixed $paymentData = null): array
    {
        $validator = Validator::make(['payment' => $paymentData ?? $response->json()], [
            'payment' => ['required', 'array'],
            'payment.id' => ['required', 'string', 'regex:/^pay_[a-zA-Z0-9_]+$/D', 'max:255'],
            'payment.customer' => ['required', 'string', 'regex:/^cus_[a-zA-Z0-9]+$/D'],
            'payment.billingType' => ['required', 'string', 'in:PIX'],
            'payment.value' => ['required', 'numeric', 'decimal:0,2', 'between:0.01,9999999999.99'],
            'payment.dueDate' => ['required', 'string', 'date_format:Y-m-d'],
            'payment.status' => ['required', 'string', Rule::in([
                'PENDING', 'RECEIVED', 'CONFIRMED', 'OVERDUE', 'REFUNDED', 'RECEIVED_IN_CASH',
                'REFUND_REQUESTED', 'REFUND_IN_PROGRESS', 'CHARGEBACK_REQUESTED', 'CHARGEBACK_DISPUTE',
                'AWAITING_CHARGEBACK_REVERSAL', 'DUNNING_REQUESTED', 'DUNNING_RECEIVED', 'AWAITING_RISK_ANALYSIS',
            ])],
            'payment.deleted' => ['required', 'boolean:strict'],
            'payment.externalReference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'payment.description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'payment.invoiceUrl' => ['sometimes', 'nullable', 'string', 'url:https'],
        ]);
        if ($validator->fails()) {
            throw new AsaasRequestException($operation, 'invalid_response', $response->status(), outcomeUnknown: $creating);
        }
        $data = $validator->validated()['payment'];

        return [
            'external_id' => $data['id'],
            'customer_external_id' => $data['customer'],
            'external_reference' => $data['externalReference'] ?? null,
            'amount_cents' => (int) round($data['value'] * 100),
            'due_date' => $data['dueDate'],
            'description' => $data['description'] ?? null,
            'billing_type' => $data['billingType'],
            'payment_status' => $data['status'],
            'invoice_url' => filled($data['invoiceUrl'] ?? null) ? $data['invoiceUrl'] : null,
            'deleted' => $data['deleted'],
        ];
    }
}
