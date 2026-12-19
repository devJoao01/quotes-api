<?php

declare(strict_types=1);

namespace App\Modules\Materials\Models;

use App\Modules\Quotes\Models\Quote;
use Database\Factories\QuoteMaterialFactory;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'quote_id',
    'name',
    'quantity',
    'image_key',
])]
#[UseFactory(QuoteMaterialFactory::class)]
class QuoteMaterial extends Model
{
    /** @use HasFactory<QuoteMaterialFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'quote_id' => 'integer',
            'quantity' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Quote, $this> */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    public function resolveRouteBindingQuery(mixed $query, mixed $value, mixed $field = null): Builder
    {
        $identifier = filter_var(ltrim((string) $value, '0'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => PHP_INT_MAX],
        ]);

        if ($identifier === false) {
            throw (new ModelNotFoundException)->setModel(self::class, [$value]);
        }

        return parent::resolveRouteBindingQuery($query, $identifier, $field);
    }
}
