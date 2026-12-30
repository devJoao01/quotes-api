<?php

declare(strict_types=1);

namespace App\Integrations\Sinpres\Adapters;

use App\Integrations\Sinpres\Contracts\SinpresClientContract;
use App\Integrations\Sinpres\Exceptions\SinpresRequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;

class SinpresClient implements SinpresClientContract
{
    /**
     * @param  array{query?: string|null, unit?: string|null, page?: int, per_page?: int}  $filters
     * @return array{data: list<array{code: int, name: string, unit: string, image_url: string|null}>, meta: array{page: int, per_page: int, total: int|null, total_pages: int|null, has_next_page: bool}}
     */
    public function search(array $filters): array
    {
        $query = Arr::where([
            'search' => $filters['query'] ?? null,
            'unit' => $filters['unit'] ?? null,
            'page' => $filters['page'] ?? 1,
            'limit' => $filters['per_page'] ?? 15,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
        $response = $this->request('items', $query);
        $body = $response->json();
        if (Validator::make(['response' => $body], [
            'response' => ['required', 'array'],
            'response.data' => ['present', 'array', 'list'],
            'response.meta' => ['required', 'array'],
            'response.meta.page' => ['required', 'integer:strict', 'min:1'],
            'response.meta.limit' => ['required', 'integer:strict', 'between:1,100'],
            'response.meta.total' => ['present', 'nullable', 'integer:strict', 'min:0'],
            'response.meta.totalPages' => ['present', 'nullable', 'integer:strict', 'min:0'],
            'response.meta.hasNextPage' => ['required', 'boolean:strict'],
        ])->fails()) {
            throw new SinpresRequestException($response->status());
        }

        $meta = $body['meta'];

        return [
            'data' => collect($body['data'])->map(fn (mixed $item): array => $this->normalizeItem($item))->all(),
            'meta' => [
                'page' => $meta['page'],
                'per_page' => $meta['limit'],
                'total' => $meta['total'],
                'total_pages' => $meta['totalPages'],
                'has_next_page' => $meta['hasNextPage'],
            ],
        ];
    }

    /** @return array{code: int, name: string, unit: string, image_url: string|null}|null */
    public function find(int $code): ?array
    {
        $response = $this->request('items/'.$code, allowNotFound: true);
        if ($response->notFound()) {
            return null;
        }

        $item = $this->normalizeItem($response->json('data'));
        if ($item['code'] !== $code) {
            throw new SinpresRequestException($response->status());
        }

        return $item;
    }

    /** @return list<string> */
    public function units(): array
    {
        $response = $this->request('units');
        $units = $response->json('data');
        if (Validator::make(['units' => $units], [
            'units' => ['present', 'array', 'list'],
            'units.*' => ['required', 'string', 'regex:~^[A-Z0-9][A-Z0-9./-]{0,23}$~D'],
        ])->fails()) {
            throw new SinpresRequestException($response->status());
        }

        return collect($units)->uniqueStrict()->values()->all();
    }

    /** @param array<string, string|int> $query */
    private function request(string $path, array $query = [], bool $allowNotFound = false): Response
    {
        try {
            $response = Http::sinpres()->get('/api/v1/sectors/civil-construction/'.$path, $query);
        } catch (ConnectionException) {
            throw new SinpresRequestException;
        } catch (RequestException $exception) {
            throw $this->requestFailure($exception->response);
        }

        if (! $response->successful() && ! ($allowNotFound && $response->notFound())) {
            throw $this->requestFailure($response);
        }

        return $response;
    }

    private function requestFailure(Response $response): SinpresRequestException
    {
        $retryAfter = $response->tooManyRequests() ? filter_var($response->header('Retry-After'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 3600],
        ]) : false;

        return new SinpresRequestException($response->status(), is_int($retryAfter) ? $retryAfter : null);
    }

    /** @return array{code: int, name: string, unit: string, image_url: string|null} */
    private function normalizeItem(mixed $item): array
    {
        if (Validator::make(['item' => $item], [
            'item' => ['required', 'array'],
            'item.code' => ['required', 'integer:strict', 'min:1'],
            'item.description' => ['required', 'string'],
            'item.unit' => ['required', 'string'],
        ])->fails()) {
            throw new SinpresRequestException;
        }

        $image = $item['imageUrl'] ?? null;
        if (! is_string($image) || ! filter_var($image, FILTER_VALIDATE_URL)
            || parse_url($image, PHP_URL_SCHEME) !== 'https'
            || parse_url($image, PHP_URL_USER) !== null || parse_url($image, PHP_URL_PASS) !== null) {
            $image = null;
        }

        return [
            'code' => $item['code'],
            'name' => trim($item['description']),
            'unit' => trim($item['unit']),
            'image_url' => $image,
        ];
    }
}
