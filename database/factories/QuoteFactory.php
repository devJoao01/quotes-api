<?php

namespace Database\Factories;

use App\Modules\Clients\Models\Client;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Quote>
 */
class QuoteFactory extends Factory
{
    /** @var class-string<Quote> */
    protected $model = Quote::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'client_id' => Client::factory(),
            'number' => 'QUO-'.fake()->unique()->numerify('########'),
            'approved_version_id' => null,
            'work_status' => 'open',
            'completed_at' => null,
        ];
    }

    public function completed(): static
    {
        return $this->state(fn (): array => [
            'work_status' => 'completed',
            'completed_at' => now(),
        ]);
    }
}
