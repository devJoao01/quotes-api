<?php

namespace Database\Factories;

use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteCancellation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<QuoteCancellation>
 */
class QuoteCancellationFactory extends Factory
{
    /** @var class-string<QuoteCancellation> */
    protected $model = QuoteCancellation::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'quote_id' => Quote::factory(),
            'reason' => fake()->sentence(),
            'cancelled_at' => now(),
            'agreed_amount_cents' => null,
            'settled_at' => null,
            'notes' => null,
        ];
    }

    public function settled(): static
    {
        return $this->state(fn (): array => [
            'agreed_amount_cents' => fake()->numberBetween(0, 1000000),
            'settled_at' => now(),
        ]);
    }
}
