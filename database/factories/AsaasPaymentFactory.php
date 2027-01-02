<?php

namespace Database\Factories;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Models\AsaasCustomer;
use App\Integrations\Asaas\Payment\Models\AsaasPayment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AsaasPayment>
 */
class AsaasPaymentFactory extends Factory
{
    /** @var class-string<AsaasPayment> */
    protected $model = AsaasPayment::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'asaas_account_id' => null,
            'asaas_customer_id' => fn (array $attributes): AsaasCustomerFactory => AsaasCustomer::factory()
                ->when($attributes['asaas_account_id'] !== null, fn (AsaasCustomerFactory $factory): AsaasCustomerFactory => $factory
                    ->for(AsaasAccount::findOrFail($attributes['asaas_account_id']), 'account'))
                ->state([
                    'external_id' => 'cus_'.fake()->numerify('############'),
                    'status' => 'linked',
                    'linked_at' => now(),
                ]),
            'external_reference' => (string) Str::uuid(),
            'external_id' => null,
            'amount_cents' => fake()->numberBetween(100, 1000000),
            'due_date' => today()->addWeek(),
            'description' => 'Cobrança de serviço de pintura residencial',
            'creation_status' => 'pending',
            'payment_status' => null,
            'creation_started_at' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (AsaasPayment $payment): void {
            if ($payment->asaas_account_id === null) {
                $payment->account()->associate($payment->customer->account);
            }
        });
    }

    public function creating(): static
    {
        return $this->state(fn (): array => [
            'creation_status' => 'creating',
            'creation_started_at' => now(),
        ]);
    }

    public function uncertain(): static
    {
        return $this->creating()->state(['creation_status' => 'uncertain']);
    }

    public function created(): static
    {
        return $this->creating()->state(fn (): array => [
            'creation_status' => 'created',
            'external_id' => 'pay_'.fake()->numerify('############'),
            'payment_status' => 'PENDING',
        ]);
    }
}
