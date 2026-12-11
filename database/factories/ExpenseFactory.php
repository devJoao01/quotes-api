<?php

namespace Database\Factories;

use App\Modules\Finance\Models\Expense;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Expense>
 */
class ExpenseFactory extends Factory
{
    /** @var class-string<Expense> */
    protected $model = Expense::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'quote_id' => null,
            'description' => fake()->sentence(),
            'category' => 'materials',
            'amount_cents' => fake()->numberBetween(100, 1000000),
            'paid_at' => now(),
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
