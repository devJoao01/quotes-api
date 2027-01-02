<?php

namespace Database\Factories;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Webhook\Models\AsaasWebhookEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AsaasWebhookEvent>
 */
class AsaasWebhookEventFactory extends Factory
{
    protected $model = AsaasWebhookEvent::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'asaas_account_id' => AsaasAccount::factory(),
            'external_id' => 'evt_'.fake()->uuid().'&'.fake()->numerify('#########'),
            'event' => 'PAYMENT_RECEIVED',
            'payment_external_id' => 'pay_'.fake()->numerify('############'),
            'payment_reference' => null,
            'status' => 'pending',
            'attempts' => 0,
            'last_error' => null,
            'processed_at' => null,
        ];
    }
}
