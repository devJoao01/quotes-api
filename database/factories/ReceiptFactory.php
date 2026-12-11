<?php

namespace Database\Factories;

use App\Modules\Finance\Models\Receipt;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Receipt>
 */
class ReceiptFactory extends Factory
{
    /** @var class-string<Receipt> */
    protected $model = Receipt::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'quote_id' => Quote::factory(),
            'amount_cents' => fake()->numberBetween(100, 1000000),
            'payment_method' => 'pix',
            'received_at' => now(),
            'notes' => null,
            'voided_at' => null,
            'void_reason' => null,
        ];
    }

    public function voided(): static
    {
        return $this->state(fn (): array => [
            'voided_at' => now(),
            'void_reason' => fake()->sentence(),
        ]);
    }
}
