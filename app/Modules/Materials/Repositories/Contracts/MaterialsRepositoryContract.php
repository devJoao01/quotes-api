<?php

declare(strict_types=1);

namespace App\Modules\Materials\Repositories\Contracts;

use App\Modules\Materials\Models\QuoteMaterial;
use App\Modules\Materials\Repositories\MaterialsRepository;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Container\Attributes\Bind;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

#[Bind(MaterialsRepository::class)]
interface MaterialsRepositoryContract
{
    /** @return Collection<int, QuoteMaterial> */
    public function forQuote(Quote $quote): Collection;

    /** @return LengthAwarePaginator<int, QuoteMaterial> */
    public function paginateForQuote(Quote $quote, int $perPage, int $page, ?string $query): LengthAwarePaginator;

    public function lockQuote(Quote $quote): Quote;

    public function lockMaterial(Quote $quote, QuoteMaterial $material): QuoteMaterial;

    /** @param array<string, mixed> $data */
    public function create(Quote $quote, array $data): QuoteMaterial;

    /** @param array<string, mixed> $data */
    public function update(QuoteMaterial $material, array $data): QuoteMaterial;

    public function delete(QuoteMaterial $material): void;
}
