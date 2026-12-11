<?php

namespace App\Modules\Fiscal\Models;

use App\Modules\Quotes\Models\QuoteVersion;
use Database\Factories\FiscalInvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'quote_version_id',
    'provider',
    'environment',
    'external_id',
    'request_key',
    'status',
    'amount_cents',
    'request_snapshot',
    'pdf_url',
    'last_error',
    'requested_at',
    'issued_at',
])]
#[Hidden(['request_snapshot', 'last_error'])]
#[UseFactory(FiscalInvoiceFactory::class)]
class FiscalInvoice extends Model
{
    /** @use HasFactory<FiscalInvoiceFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'quote_version_id' => 'integer',
            'amount_cents' => 'integer',
            'request_snapshot' => 'array',
            'requested_at' => 'datetime',
            'issued_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<QuoteVersion, $this> */
    public function quoteVersion(): BelongsTo
    {
        return $this->belongsTo(QuoteVersion::class);
    }
}
