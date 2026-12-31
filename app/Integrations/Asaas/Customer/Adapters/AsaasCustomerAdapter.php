<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Customer\Adapters;

use App\Integrations\Asaas\Customer\Contracts\CustomerGatewayContract;
use App\Integrations\Asaas\Exceptions\AsaasRequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

class AsaasCustomerAdapter implements CustomerGatewayContract
{
    public function __construct(private readonly PendingRequest $client) {}

    /**
     * @param  array{name: string, document: string, external_reference: string, email?: string|null, phone?: string|null, address?: string|null, address_number?: string|null, complement?: string|null, district?: string|null, postal_code?: string|null, notification_disabled?: bool}  $data
     * @return array{external_id: string, name: string, document: string, email: string|null, phone: string|null, external_reference: string|null, deleted: bool}
     */
    public function create(array $data): array
    {
        $validator = Validator::make($data, [
            'name' => ['required', 'string', 'max:255'],
            'document' => ['required', 'string', 'regex:/^(?:[0-9]{11}|[0-9]{14})$/D'],
            'external_reference' => ['required', 'string', 'max:255'],
            'email' => ['sometimes', 'nullable', 'string', 'email:rfc', 'max:255'],
            'phone' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9]{10,11}$/D'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address_number' => ['sometimes', 'nullable', 'string', 'max:255'],
            'complement' => ['sometimes', 'nullable', 'string', 'max:255'],
            'district' => ['sometimes', 'nullable', 'string', 'max:255'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'regex:/^[0-9]{8}$/D'],
            'notification_disabled' => ['sometimes', 'boolean:strict'],
        ]);
        if ($validator->fails()) {
            throw new InvalidArgumentException('Invalid customer data for the payment gateway.');
        }

        $response = $this->request('POST', 'customers', $this->formatRequest($validator->validated()));

        return $this->formatCustomer($response, 'create_customer', true);
    }

    /** @return array{external_id: string, name: string, document: string, email: string|null, phone: string|null, external_reference: string|null, deleted: bool}|null */
    public function find(string $externalId): ?array
    {
        if (! preg_match('/^cus_[a-zA-Z0-9]+$/D', $externalId)) {
            throw new InvalidArgumentException('Invalid customer identifier for the payment gateway.');
        }

        $response = $this->request('GET', 'customers/'.$externalId);
        if ($response->notFound()) {
            return null;
        }

        $customer = $this->formatCustomer($response, 'find_customer', false);
        if ($customer['external_id'] !== $externalId) {
            throw new AsaasRequestException('find_customer', 'invalid_response', $response->status());
        }

        return $customer;
    }

    /** @return array{status: 'not_found'|'found'|'ambiguous', customer: array{external_id: string, name: string, document: string, email: string|null, phone: string|null, external_reference: string|null, deleted: bool}|null} */
    public function findByDocument(string $document): array
    {
        $validator = Validator::make(['document' => $document], [
            'document' => ['required', 'string', 'regex:/^(?:[0-9]{11}|[0-9]{14})$/D'],
        ]);
        if ($validator->fails()) {
            throw new InvalidArgumentException('Invalid customer document for the payment gateway.');
        }

        $operation = 'find_customer_by_document';
        $response = $this->request('GET', 'customers', [
            'cpfCnpj' => $document,
            'limit' => 2,
            'offset' => 0,
        ], $operation);
        $data = $response->json();
        $validator = Validator::make(['result' => $data], [
            'result' => ['required', 'array'],
            'result.object' => ['required', 'string', 'in:list'],
            'result.hasMore' => ['required', 'boolean:strict'],
            'result.totalCount' => ['required', 'integer:strict', 'min:0'],
            'result.limit' => ['required', 'integer:strict', 'between:1,2'],
            'result.offset' => ['required', 'integer:strict', 'in:0'],
            'result.data' => ['present', 'array', 'list', 'max:2'],
        ]);
        if ($validator->fails()) {
            throw new AsaasRequestException($operation, 'invalid_response', $response->status());
        }

        $count = count($data['data']);
        if ($count !== min($data['totalCount'], $data['limit'])
            || $data['hasMore'] !== ($data['totalCount'] > $count)) {
            throw new AsaasRequestException($operation, 'invalid_response', $response->status());
        }

        $customers = collect($data['data'])->map(function (mixed $customerData) use ($response, $operation, $document): array {
            $customer = $this->formatCustomerData($customerData, $response, $operation, false);
            if ($customer['document'] !== $document || $customer['deleted']) {
                throw new AsaasRequestException($operation, 'invalid_response', $response->status());
            }

            return $customer;
        });

        if ($count > 1 || $data['hasMore'] || $data['totalCount'] > 1) {
            return ['status' => 'ambiguous', 'customer' => null];
        }

        return $count === 0
            ? ['status' => 'not_found', 'customer' => null]
            : ['status' => 'found', 'customer' => $customers->sole()];
    }

    /** @param array<string, mixed> $data */
    private function request(string $method, string $path, array $data = [], ?string $operation = null): Response
    {
        $creating = $method === 'POST';
        $operation ??= $creating ? 'create_customer' : 'find_customer';
        try {
            $options = $creating ? ['json' => $data] : ($data === [] ? [] : ['query' => $data]);
            $response = $this->client->send($method, $path, $options);
        } catch (ConnectionException) {
            throw new AsaasRequestException($operation, 'connection', outcomeUnknown: $creating);
        }

        if ($response->successful() || ($operation === 'find_customer' && $response->notFound())) {
            return $response;
        }

        $status = $response->status();
        $category = match (true) {
            $response->unauthorized() || $response->forbidden() => 'authentication',
            $response->tooManyRequests() => 'rate_limited',
            $response->requestTimeout() || $status === 504 => 'timeout',
            $response->serverError() => 'unavailable',
            $response->clientError() => 'rejected',
            default => 'unexpected_status',
        };
        $retryAfter = $status === 429 ? filter_var($response->header('Retry-After'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 3600],
        ]) : false;

        throw new AsaasRequestException(
            $operation, $category, $status, $this->formatErrorCodes($response),
            $creating && ($status >= 500 || $status === 408 || $status < 400),
            is_int($retryAfter) ? $retryAfter : null,
        );
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function formatRequest(array $data): array
    {
        $phone = $data['phone'] ?? null;

        return [
            'name' => trim($data['name']),
            'cpfCnpj' => $data['document'],
            'externalReference' => $data['external_reference'],
            'notificationDisabled' => $data['notification_disabled'] ?? true,
            ...Arr::whereNotNull([
                'email' => $data['email'] ?? null,
                'address' => $data['address'] ?? null,
                'addressNumber' => $data['address_number'] ?? null,
                'complement' => $data['complement'] ?? null,
                'province' => $data['district'] ?? null,
                'postalCode' => $data['postal_code'] ?? null,
                'phone' => strlen($phone ?? '') === 10 ? $phone : null,
                'mobilePhone' => strlen($phone ?? '') === 11 ? $phone : null,
            ]),
        ];
    }

    /** @return array{external_id: string, name: string, document: string, email: string|null, phone: string|null, external_reference: string|null, deleted: bool} */
    private function formatCustomer(Response $response, string $operation, bool $creating): array
    {
        return $this->formatCustomerData($response->json(), $response, $operation, $creating);
    }

    /** @return array{external_id: string, name: string, document: string, email: string|null, phone: string|null, external_reference: string|null, deleted: bool} */
    private function formatCustomerData(mixed $data, Response $response, string $operation, bool $creating): array
    {
        $validator = Validator::make(['customer' => $data], [
            'customer' => ['required', 'array'],
            'customer.id' => ['required', 'string', 'regex:/^cus_[a-zA-Z0-9]+$/D'],
            'customer.name' => ['required', 'string'],
            'customer.cpfCnpj' => ['required', 'string', 'regex:/^(?:[0-9]{11}|[0-9]{14})$/D'],
            'customer.deleted' => ['required', 'boolean:strict'],
            'customer.email' => ['sometimes', 'nullable', 'string'],
            'customer.phone' => ['sometimes', 'nullable', 'string'],
            'customer.mobilePhone' => ['sometimes', 'nullable', 'string'],
            'customer.externalReference' => ['sometimes', 'nullable', 'string'],
        ]);
        if ($validator->fails()) {
            throw new AsaasRequestException($operation, 'invalid_response', $response->status(), outcomeUnknown: $creating);
        }

        return [
            'external_id' => $data['id'],
            'name' => trim($data['name']),
            'document' => $data['cpfCnpj'],
            'email' => $this->nullableText($data['email'] ?? null),
            'phone' => $this->nullableText($data['mobilePhone'] ?? null) ?? $this->nullableText($data['phone'] ?? null),
            'external_reference' => $this->nullableText($data['externalReference'] ?? null),
            'deleted' => $data['deleted'],
        ];
    }

    private function nullableText(?string $value): ?string
    {
        return filled($value) ? trim($value) : null;
    }

    /** @return list<string> */
    private function formatErrorCodes(Response $response): array
    {
        $errors = $response->json('errors');
        if (! is_array($errors) || ! array_is_list($errors)) {
            return [];
        }

        return collect($errors)
            ->filter(fn (mixed $error): bool => is_array($error))
            ->pluck('code')
            ->filter(fn (mixed $code): bool => is_string($code)
                && preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,79}$/D', $code) === 1)
            ->uniqueStrict()
            ->values()
            ->all();
    }
}
