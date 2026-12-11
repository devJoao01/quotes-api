<?php

namespace Database\Factories;

use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteVersion;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<QuoteVersion>
 */
class QuoteVersionFactory extends Factory
{
    /** @var class-string<QuoteVersion> */
    protected $model = QuoteVersion::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'quote_id' => Quote::factory(),
            'version_number' => 1,
            'status' => 'draft',
            'client_snapshot' => [
                'name' => fake()->name(),
                'document' => fake()->numerify('###########'),
                'email' => fake()->safeEmail(),
                'phone' => fake()->phoneNumber(),
                'address' => fake()->address(),
            ],
            'service_address' => fake()->address(),
            'description' => fake()->paragraph(),
            'total_cents' => fake()->numberBetween(10000, 1000000),
            'payment_terms' => fake()->sentence(),
            'change_reason' => null,
            'approval_token_hash' => null,
            'sent_at' => null,
            'approved_at' => null,
            'client_feedback' => null,
        ];
    }

    public function sent(): static
    {
        return $this->state(fn (): array => [
            'status' => 'sent',
            'approval_token_hash' => hash('sha256', Str::random(64)),
            'sent_at' => now(),
        ]);
    }

    public function approved(): static
    {
        return $this->sent()->state(fn (): array => [
            'status' => 'approved',
            'sent_at' => now()->subDay(),
            'approved_at' => now(),
        ]);
    }
}
