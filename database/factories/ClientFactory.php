<?php

namespace Database\Factories;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Client>
 */
class ClientFactory extends Factory
{
    /** @var class-string<Client> */
    protected $model = Client::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake('pt_BR')->name(),
            'document' => fake('pt_BR')->unique()->cpf(false),
            'email' => fake()->safeEmail(),
            'phone' => fake()->numerify('419########'),
            'address' => fake('pt_BR')->address(),
        ];
    }
}
