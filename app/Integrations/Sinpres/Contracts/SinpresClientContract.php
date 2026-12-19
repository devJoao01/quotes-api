<?php

declare(strict_types=1);

namespace App\Integrations\Sinpres\Contracts;

interface SinpresClientContract
{
    /**
     * @param  array{query?: string|null, unit?: string|null, page?: int, per_page?: int}  $filters
     * @return array{data: list<array{code: int, name: string, unit: string, image_url: string|null}>, meta: array{page: int, per_page: int, total: int|null, total_pages: int|null, has_next_page: bool}}
     */
    public function search(array $filters): array;

    /** @return array{code: int, name: string, unit: string, image_url: string|null}|null */
    public function find(int $code): ?array;

    /** @return list<string> */
    public function units(): array;
}
