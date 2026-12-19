<?php

namespace Database\Factories;

use App\Modules\Materials\Models\QuoteMaterial;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<QuoteMaterial>
 */
class QuoteMaterialFactory extends Factory
{
    /** @var class-string<QuoteMaterial> */
    protected $model = QuoteMaterial::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'quote_id' => Quote::factory(),
            'name' => fake()->words(3, true),
            'quantity' => fake()->randomFloat(2, 0.01, 100),
            'image_key' => null,
        ];
    }

    public function withImage(): static
    {
        return $this->state(fn (): array => [
            'image_key' => 'quote-materials/'.Str::uuid().'.jpg',
        ]);
    }
}
