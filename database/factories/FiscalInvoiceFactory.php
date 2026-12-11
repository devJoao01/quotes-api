<?php

namespace Database\Factories;

use App\Modules\Fiscal\Models\FiscalInvoice;
use App\Modules\Quotes\Models\QuoteVersion;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<FiscalInvoice>
 */
class FiscalInvoiceFactory extends Factory
{
    /** @var class-string<FiscalInvoice> */
    protected $model = FiscalInvoice::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'quote_version_id' => QuoteVersion::factory(),
            'provider' => 'nfe_io',
            'environment' => 'development',
            'external_id' => null,
            'request_key' => (string) Str::uuid(),
            'status' => 'requested',
            'amount_cents' => fake()->numberBetween(100, 1000000),
            'request_snapshot' => [
                'description' => fake()->sentence(),
            ],
            'pdf_url' => null,
            'last_error' => null,
            'requested_at' => now(),
            'issued_at' => null,
        ];
    }

    public function issued(): static
    {
        return $this->state(fn (): array => [
            'external_id' => (string) Str::uuid(),
            'status' => 'issued',
            'pdf_url' => 'https://example.test/invoices/'.Str::uuid().'.pdf',
            'requested_at' => now()->subDay(),
            'issued_at' => now(),
        ]);
    }

    public function failed(): static
    {
        return $this->state(fn (): array => [
            'status' => 'failed',
            'last_error' => 'Synthetic provider failure.',
        ]);
    }
}
