<?php

declare(strict_types=1);

namespace App\Modules\Materials\Repositories\Contracts;

use App\Modules\Materials\Models\QuoteMaterial;
use App\Modules\Materials\Repositories\MaterialsRepository;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Container\Attributes\Bind;
use Illuminate\Database\Eloquent\Collection;

#[Bind(MaterialsRepository::class)]
interface MaterialsRepositoryContract
{
    /** @return Collection<int, QuoteMaterial> */
    public function forQuote(Quote $quote): Collection;
}
