<?php

namespace App\Modules\Quotes\Models;

use Database\Factories\QuoteCancellationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'quote_id',
    'reason',
    'cancelled_at',
    'agreed_amount_cents',
    'settled_at',
    'notes',
])]
#[UseFactory(QuoteCancellationFactory::class)]
class QuoteCancellation extends Model
{
    /** @use HasFactory<QuoteCancellationFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'quote_id' => 'integer',
            'cancelled_at' => 'datetime',
            'agreed_amount_cents' => 'integer',
            'settled_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Quote, $this> */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }
}
