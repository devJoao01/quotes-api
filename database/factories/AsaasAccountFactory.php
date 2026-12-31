<?php

namespace Database\Factories;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Modules\Auth\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AsaasAccount>
 */
class AsaasAccountFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'environment' => 'sandbox',
            'agency' => '0001',
            'account' => (string) fake()->unique()->numberBetween(100000, 999999999),
            'account_digit' => '1',
            'api_key' => 'fake-asaas-account-key',
            'connection_version' => (string) Str::uuid(),
            'verified_at' => now(),
            'disconnected_at' => null,
        ];
    }
}
