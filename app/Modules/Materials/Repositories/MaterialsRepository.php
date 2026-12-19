<?php

declare(strict_types=1);

namespace App\Modules\Materials\Repositories;

use App\Modules\Materials\Models\QuoteMaterial;
use App\Modules\Materials\Repositories\Contracts\MaterialsRepositoryContract;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class MaterialsRepository implements MaterialsRepositoryContract
{
    /** @return Collection<int, QuoteMaterial> */
    public function forQuote(Quote $quote): Collection
    {
        return $quote->materials()->orderBy('id')->get();
    }

    /** @return LengthAwarePaginator<int, QuoteMaterial> */
    public function paginateForQuote(Quote $quote, int $perPage, int $page, ?string $query): LengthAwarePaginator
    {
        return $quote->materials()
            ->when($query !== null && $query !== '', fn (Builder $materials): Builder => $materials->whereLike('name', '%'.addcslashes($query, '\\%_').'%'))
            ->orderBy('id')
            ->paginate(perPage: $perPage, page: $page);
    }

    public function lockQuote(Quote $quote): Quote
    {
        return $quote->refreshForUpdate();
    }

    public function lockMaterial(Quote $quote, QuoteMaterial $material): QuoteMaterial
    {
        return $quote->materials()->whereKey($material->getKey())->lockForUpdate()->firstOrFail();
    }

    /** @param array<string, mixed> $data */
    public function create(Quote $quote, array $data): QuoteMaterial
    {
        return $quote->materials()->create($data);
    }

    /** @param array<string, mixed> $data */
    public function update(QuoteMaterial $material, array $data): QuoteMaterial
    {
        if ($data !== []) {
            $material->update($data);
        }

        return $material->refresh();
    }

    public function delete(QuoteMaterial $material): void
    {
        $material->delete();
    }
}
