<?php

declare(strict_types=1);

namespace App\Modules\Materials\Repositories;

use App\Modules\Materials\Models\QuoteMaterial;
use App\Modules\Materials\Repositories\Contracts\MaterialsRepositoryContract;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Database\Eloquent\Collection;

class MaterialsRepository implements MaterialsRepositoryContract
{
    /** @return Collection<int, QuoteMaterial> */
    public function forQuote(Quote $quote): Collection
    {
        return $quote->materials()->orderBy('id')->get();
    }
}
