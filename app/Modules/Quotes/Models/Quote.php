<?php

namespace App\Modules\Quotes\Models;

use App\Modules\Clients\Models\Client;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\Receipt;
use App\Modules\Materials\Models\QuoteMaterial;
use Database\Factories\QuoteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Laravel\Scout\Searchable;

#[Fillable([
    'client_id',
    'number',
    'approved_version_id',
    'work_status',
    'completed_at',
])]
#[UseFactory(QuoteFactory::class)]
class Quote extends Model
{
    /** @use HasFactory<QuoteFactory> */
    use HasFactory;

    use Searchable;

    /** @return array{number: string} */
    public function toSearchableArray(): array
    {
        return ['number' => $this->number];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'client_id' => 'integer',
            'approved_version_id' => 'integer',
            'completed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return HasMany<QuoteVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(QuoteVersion::class);
    }

    /** @return BelongsTo<QuoteVersion, $this> */
    public function approvedVersion(): BelongsTo
    {
        return $this->belongsTo(QuoteVersion::class, 'approved_version_id');
    }

    /** @return HasMany<QuoteMaterial, $this> */
    public function materials(): HasMany
    {
        return $this->hasMany(QuoteMaterial::class);
    }

    /** @return HasMany<Receipt, $this> */
    public function receipts(): HasMany
    {
        return $this->hasMany(Receipt::class);
    }

    /** @return HasMany<Expense, $this> */
    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /** @return HasOne<QuoteCancellation, $this> */
    public function cancellation(): HasOne
    {
        return $this->hasOne(QuoteCancellation::class);
    }
}
