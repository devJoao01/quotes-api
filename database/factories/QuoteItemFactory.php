<?php

namespace Database\Factories;

use App\Modules\Quotes\Models\QuoteItem;
use App\Modules\Quotes\Models\QuoteVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<QuoteItem>
 */
class QuoteItemFactory extends Factory
{
    /** @var class-string<QuoteItem> */
    protected $model = QuoteItem::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'quote_version_id' => QuoteVersion::factory(),
            'description' => fake()->sentence(),
            'position' => 0,
        ];
    }
}
