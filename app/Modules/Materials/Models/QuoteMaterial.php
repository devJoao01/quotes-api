<?php

declare(strict_types=1);

namespace App\Modules\Materials\Models;

use App\Modules\Quotes\Models\Quote;
use Database\Factories\QuoteMaterialFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'quote_id',
    'name',
    'description',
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
        ];
    }

    /** @return BelongsTo<Quote, $this> */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }
}
