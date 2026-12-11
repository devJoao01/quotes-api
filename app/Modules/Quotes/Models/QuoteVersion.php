<?php

namespace App\Modules\Quotes\Models;

use App\Modules\Fiscal\Models\FiscalInvoice;
use Database\Factories\QuoteVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'quote_id',
    'version_number',
    'status',
    'client_snapshot',
    'service_address',
    'description',
    'total_cents',
    'payment_terms',
    'change_reason',
    'approval_token_hash',
    'sent_at',
    'approved_at',
    'client_feedback',
])]
#[Hidden(['approval_token_hash'])]
#[UseFactory(QuoteVersionFactory::class)]
class QuoteVersion extends Model
{
    /** @use HasFactory<QuoteVersionFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'quote_id' => 'integer',
            'version_number' => 'integer',
            'client_snapshot' => 'array',
            'total_cents' => 'integer',
            'sent_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Quote, $this> */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(Quote::class);
    }

    /** @return HasMany<QuoteItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(QuoteItem::class);
    }

    /** @return HasMany<FiscalInvoice, $this> */
    public function fiscalInvoices(): HasMany
    {
        return $this->hasMany(FiscalInvoice::class);
    }
}
