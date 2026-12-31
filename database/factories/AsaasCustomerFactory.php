<?php

namespace Database\Factories;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Models\AsaasCustomer;
use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AsaasCustomer>
 */
class AsaasCustomerFactory extends Factory
{
    /** @var class-string<AsaasCustomer> */
    protected $model = AsaasCustomer::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'asaas_account_id' => AsaasAccount::factory(),
            'client_id' => fn (array $attributes): int => Client::factory()
                ->forUser()
                ->recycle(User::findOrFail(AsaasAccount::findOrFail($attributes['asaas_account_id'])->user_id))
                ->create()->id,
            'document' => fn (array $attributes): string => Client::findOrFail($attributes['client_id'])->document,
            'external_reference' => (string) Str::uuid(),
            'external_id' => null,
            'status' => 'pending',
            'creation_started_at' => null,
            'linked_at' => null,
        ];
    }
}
