<?php

declare(strict_types=1);

namespace App\Integrations\Sinpres\Adapters;

use App\Integrations\Sinpres\Contracts\SinpresClientContract;
use App\Integrations\Sinpres\Exceptions\SinpresRequestException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

class SinpresClient implements SinpresClientContract
{
    /**
     * @param  array{query?: string|null, unit?: string|null, page?: int, per_page?: int}  $filters
     * @return array{data: list<array{code: int, name: string, unit: string, image_url: string|null}>, meta: array{page: int, per_page: int, total: int|null, total_pages: int|null, has_next_page: bool}}
     */
    public function search(array $filters): array
    {
        $query = array_filter([
            'search' => $filters['query'] ?? null,
            'unit' => $filters['unit'] ?? null,
            'page' => $filters['page'] ?? 1,
            'limit' => $filters['per_page'] ?? 15,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
        $response = $this->request('items', $query);
        $body = $response->json();
        $meta = is_array($body) ? ($body['meta'] ?? null) : null;

        if (! is_array($body) || ! is_array($body['data'] ?? null) || ! array_is_list($body['data'])
            || ! is_array($meta)
            || ! is_int($meta['page'] ?? null) || $meta['page'] < 1
            || ! is_int($meta['limit'] ?? null) || $meta['limit'] < 1 || $meta['limit'] > 100
            || ! array_key_exists('total', $meta) || ! $this->nullableCount($meta['total'])
            || ! array_key_exists('totalPages', $meta) || ! $this->nullableCount($meta['totalPages'])
            || ! is_bool($meta['hasNextPage'] ?? null)) {
            throw new SinpresRequestException($response->status());
        }

        return [
            'data' => array_map(fn (mixed $item): array => $this->normalizeItem($item), $body['data']),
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
        if (! is_array($units) || ! array_is_list($units)) {
            throw new SinpresRequestException($response->status());
        }

        foreach ($units as $unit) {
            if (! is_string($unit) || ! preg_match('~^[A-Z0-9][A-Z0-9./-]{0,23}$~D', $unit)) {
                throw new SinpresRequestException($response->status());
            }
        }

        return array_values(array_unique($units));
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
        $retryAfter = $response->status() === 429 ? filter_var($response->header('Retry-After'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 3600],
        ]) : false;

        return new SinpresRequestException($response->status(), is_int($retryAfter) ? $retryAfter : null);
    }

    /** @return array{code: int, name: string, unit: string, image_url: string|null} */
    private function normalizeItem(mixed $item): array
    {
        if (! is_array($item) || ! is_int($item['code'] ?? null) || $item['code'] < 1
            || ! is_string($item['description'] ?? null) || trim($item['description']) === ''
            || ! is_string($item['unit'] ?? null) || trim($item['unit']) === '') {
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

    private function nullableCount(mixed $value): bool
    {
        return $value === null || (is_int($value) && $value >= 0);
    }
}
