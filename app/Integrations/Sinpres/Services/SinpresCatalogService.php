<?php

declare(strict_types=1);

namespace App\Integrations\Sinpres\Services;

use App\Integrations\Sinpres\Contracts\SinpresClientContract;
use Closure;
use Illuminate\Support\Facades\Cache;

class SinpresCatalogService
{
    public function __construct(private readonly SinpresClientContract $client) {}

    /**
     * @param  array{query?: string|null, unit?: string|null, page?: int|string, per_page?: int|string}  $filters
     * @return array{data: list<array{code: int, name: string, unit: string, image_url: string|null}>, meta: array{page: int, per_page: int, total: int|null, total_pages: int|null, has_next_page: bool}}
     */
    public function search(array $filters): array
    {
        $query = isset($filters['query']) ? trim($filters['query']) : '';
        $unit = isset($filters['unit']) ? strtoupper(trim($filters['unit'])) : '';
        $filters = [
            'query' => $query === '' ? null : $query,
            'unit' => $unit === '' ? null : $unit,
            'page' => (int) ($filters['page'] ?? 1),
            'per_page' => (int) ($filters['per_page'] ?? 15),
        ];

        return $this->remember('search', $filters, fn (): array => $this->client->search($filters));
    }

    /** @return array{code: int, name: string, unit: string, image_url: string|null}|null */
    public function find(int $code): ?array
    {
        return $this->remember('item', ['code' => $code], fn (): ?array => $this->client->find($code));
    }

    /** @return list<string> */
    public function units(): array
    {
        return $this->remember('units', [], fn (): array => $this->client->units());
    }

    /** @param array<string, string|int|null> $parameters */
    private function remember(string $operation, array $parameters, Closure $callback): mixed
    {
        $ttl = (int) config('services.sinpres.cache_ttl', 300);
        if ($ttl <= 0) {
            return $callback();
        }

        $key = 'sinpres:v1:'.$operation.':'.hash('sha256', json_encode([
            'base_url' => rtrim((string) config('services.sinpres.base_url'), '/'),
            'parameters' => $parameters,
        ], JSON_THROW_ON_ERROR));

        return Cache::remember($key, $ttl, $callback);
    }
}
