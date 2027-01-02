<?php

declare(strict_types=1);

namespace App\Integrations\Asaas\Services;

use App\Integrations\Asaas\Exceptions\AsaasRequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Validator;

class AsaasHttpClient
{
    public function __construct(private readonly PendingRequest $client) {}

    /** @param array<string, mixed> $query */
    public function get(string $path, string $operation, bool $allowNotFound = false, array $query = []): Response
    {
        return $this->request('GET', $path, $operation, $query, allowNotFound: $allowNotFound);
    }

    /** @param array<string, mixed> $data */
    public function post(string $path, string $operation, array $data): Response
    {
        return $this->request('POST', $path, $operation, $data);
    }

    /** @param array<string, mixed> $data */
    private function request(string $method, string $path, string $operation, array $data = [], bool $allowNotFound = false): Response
    {
        $creating = $method === 'POST';
        try {
            $response = $creating ? $this->client->post($path, $data) : $this->client->get($path, $data);
        } catch (ConnectionException) {
            throw new AsaasRequestException($operation, 'connection', outcomeUnknown: $creating);
        }
        if ($response->successful() || ($allowNotFound && $response->notFound())) {
            return $response;
        }

        $category = match (true) {
            $response->unauthorized() || $response->forbidden() => 'authentication',
            $response->tooManyRequests() => 'rate_limited',
            $response->requestTimeout() || $response->status() === 504 => 'timeout',
            $response->serverError() => 'unavailable',
            $response->clientError() => 'rejected',
            default => 'unexpected_status',
        };
        $retryAfter = Validator::make(['seconds' => $response->header('Retry-After')], [
            'seconds' => ['required', 'integer', 'between:1,3600', 'regex:/^[0-9]+$/D'],
        ]);
        $errors = $response->json('errors');
        $codes = collect(is_array($errors) && array_is_list($errors) ? $errors : [])
            ->filter(fn (mixed $error): bool => is_array($error))
            ->pluck('code')
            ->filter(fn (mixed $code): bool => Validator::make(['code' => $code], [
                'code' => ['required', 'string', 'regex:/^[a-zA-Z][a-zA-Z0-9_]{0,79}$/D'],
            ])->passes())
            ->uniqueStrict()->values()->all();

        throw new AsaasRequestException(
            $operation, $category, $response->status(), $codes,
            $creating && ($response->serverError() || $response->requestTimeout() || ! $response->clientError()),
            $response->tooManyRequests() && $retryAfter->passes() ? (int) $retryAfter->validated()['seconds'] : null,
        );
    }
}
