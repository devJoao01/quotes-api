<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Models\AsaasCustomer;
use App\Integrations\Asaas\Payment\Models\AsaasPayment;
use App\Integrations\Asaas\Payment\Services\AsaasPaymentService;
use App\Integrations\Asaas\Services\AsaasClientFactory;
use App\Modules\Auth\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AsaasPaymentCreationSafetyTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Payment service tests require PostgreSQL in testing.');
        }
        $this->beginConfiguredDatabaseTransaction();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.asaas' => [
            'base_url' => 'https://api-sandbox.asaas.com/v3', 'api_key' => 'fake-global-key',
            'user_agent' => 'ServiceQuotesAPI', 'connect_timeout' => 5, 'timeout' => 20,
        ]]);
    }

    public function test_another_professional_cannot_create_a_payment(): void
    {
        [$account, $customer] = $this->context();
        $this->actingAs(User::factory()->create());
        try {
            $this->service()->create($account, $customer, $this->data());
            $this->fail('Expected ownership rejection.');
        } catch (AuthorizationException) {
            Http::assertNothingSent();
            $this->assertDatabaseMissing('asaas_payments', ['asaas_customer_id' => $customer->id]);
        }
    }

    public function test_customer_from_another_account_cannot_be_charged(): void
    {
        [$account, $customer] = $this->context();
        $other = AsaasAccount::factory()->for($account->user)->create(['environment' => 'production']);
        try {
            $this->service()->create($other, $customer, $this->data());
            $this->fail('Expected account mismatch rejection.');
        } catch (ModelNotFoundException) {
            Http::assertNothingSent();
        }
    }

    public function test_local_client_ownership_is_checked_independently(): void
    {
        [$account, $customer] = $this->context();
        $customer->client->user()->associate(User::factory()->create());
        $customer->client->save();
        try {
            $this->service()->create($account, $customer, $this->data());
            $this->fail('Expected local client ownership rejection.');
        } catch (AuthorizationException) {
            Http::assertNothingSent();
        }
    }

    #[DataProvider('unavailableContexts')]
    public function test_unavailable_context_is_rejected_without_reserving_a_payment(string $change): void
    {
        [$account, $customer] = $this->context();
        $data = $this->data();
        match ($change) {
            'unlinked' => $customer->update(['status' => 'pending']),
            'invalid_external_id' => $customer->update(['external_id' => 'invalid']),
            'stale_customer' => AsaasCustomer::query()->whereKey($customer->id)->update(['external_id' => 'cus_changed']),
            'document' => $customer->client->update(['document' => 'changed-document']),
            'disconnected' => $account->update(['disconnected_at' => now(), 'api_key' => null]),
            'stale_account' => AsaasAccount::query()->whereKey($account->id)->update(['connection_version' => (string) Str::uuid()]),
        };
        try {
            $this->service()->create($account, $customer, $data);
            $this->fail('Expected unavailable context rejection.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
        Http::assertNothingSent();
        $this->assertDatabaseMissing('asaas_payments', ['external_reference' => $data['external_reference']]);
    }

    public static function unavailableContexts(): array
    {
        return [['unlinked'], ['invalid_external_id'], ['stale_customer'], ['document'], ['disconnected'], ['stale_account']];
    }

    public function test_global_reference_collision_does_not_link_a_different_account(): void
    {
        [$account, $customer] = $this->context();
        $data = $this->data();
        $existing = AsaasPayment::factory()->created()->create($data);
        $original = $existing->refresh()->getRawOriginal();
        try {
            $this->service()->create($account, $customer, $data);
            $this->fail('Expected cross-account reference collision.');
        } catch (ValidationException $exception) {
            $this->assertSame(409, $exception->status);
        }
        $this->assertSame($original, $existing->fresh()->getRawOriginal());
        $this->assertSame(1, AsaasPayment::query()->where('external_reference', $data['external_reference'])->count());
        $this->assertDatabaseMissing('asaas_payments', [
            'asaas_account_id' => $account->id, 'external_reference' => $data['external_reference'],
        ]);
        Http::assertNothingSent();
    }

    #[DataProvider('contextChanges')]
    public function test_context_changes_after_post_preserve_an_uncertain_attempt(string $change): void
    {
        [$account, $customer] = $this->context();
        $data = $this->data();
        $transactionLevel = DB::transactionLevel();
        Http::fake(function (Request $request) use ($account, $customer, $data, $change, $transactionLevel) {
            $this->assertSame($transactionLevel, DB::transactionLevel(), 'HTTP must not run inside an additional service transaction.');
            match ($change) {
                'rotation' => $account->update(['connection_version' => (string) Str::uuid()]),
                'disconnection' => $account->update(['api_key' => null, 'connection_version' => (string) Str::uuid(), 'disconnected_at' => now()]),
                'customer' => $customer->update(['external_id' => 'cus_changed']),
                'document' => $customer->client->update(['document' => 'changed-document']),
                'amount' => AsaasPayment::query()->where('external_reference', $data['external_reference'])->update(['amount_cents' => 999]),
            };

            return Http::response($this->response($request));
        });
        try {
            $this->service()->create($account, $customer, $data);
            $this->fail('Expected changed context rejection.');
        } catch (ValidationException) {
            $this->assertDatabaseHas('asaas_payments', [
                'external_reference' => $data['external_reference'], 'creation_status' => 'uncertain', 'external_id' => null,
            ]);
        }
        Http::assertSentCount(1);
    }

    public static function contextChanges(): array
    {
        return [['rotation'], ['disconnection'], ['customer'], ['document'], ['amount']];
    }

    public function test_creation_marker_blocks_a_reentrant_call_before_a_second_post(): void
    {
        [$account, $customer] = $this->context();
        $data = $this->data();
        $calls = 0;
        Http::fake(function (Request $request) use ($account, $customer, $data, &$calls) {
            $this->assertSame(1, ++$calls);
            try {
                $this->service()->create($account, $customer, $data);
                $this->fail('Expected the in-flight operation to be rejected.');
            } catch (ValidationException $exception) {
                $this->assertSame(409, $exception->status);
            }

            return Http::response($this->response($request));
        });

        $this->assertSame('created', $this->service()->create($account, $customer, $data)->creation_status);
        Http::assertSentCount(1);
    }

    public function test_rotation_between_claim_and_gateway_resolution_blocks_the_post(): void
    {
        [$account, $customer] = $this->context();
        $data = $this->data();
        $this->partialMock(AsaasClientFactory::class)->shouldReceive('payment')->once()
            ->andReturnUsing(function (AsaasAccount $claimed) use ($account) {
                $account->update(['connection_version' => (string) Str::uuid(), 'api_key' => 'fake-new-key']);

                return (new AsaasClientFactory)->payment($claimed);
            });

        try {
            $this->service()->create($account, $customer, $data);
            $this->fail('Expected stale claimed connection rejection.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('asaas_account', $exception->errors());
        }
        $this->assertDatabaseHas('asaas_payments', [
            'external_reference' => $data['external_reference'], 'creation_status' => 'pending', 'external_id' => null,
            'creation_started_at' => null,
        ]);
        Http::assertNothingSent();
    }

    public function test_local_finalization_failure_does_not_allow_another_post(): void
    {
        [$account, $customer] = $this->context();
        $data = $this->data();
        Http::fake(fn (Request $request) => Http::response($this->response($request)));
        Event::listen('eloquent.updating: '.AsaasPayment::class, function (AsaasPayment $payment): void {
            if ($payment->creation_status === 'created') {
                throw new RuntimeException('Simulated local persistence failure.');
            }
        });
        try {
            $this->service()->create($account, $customer, $data);
            $this->fail('Expected local finalization failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated local persistence failure.', $exception->getMessage());
        }
        $this->assertDatabaseHas('asaas_payments', [
            'external_reference' => $data['external_reference'], 'creation_status' => 'uncertain', 'external_id' => null,
        ]);
        try {
            $this->service()->create($account, $customer, $data);
            $this->fail('Expected uncertain outcome rejection.');
        } catch (ValidationException $exception) {
            $this->assertSame(409, $exception->status);
        }
        Http::assertSentCount(1);
    }

    public function test_duplicate_provider_id_does_not_overwrite_an_existing_payment(): void
    {
        [$account, $customer] = $this->context();
        $existing = AsaasPayment::factory()->for($account, 'account')->for($customer, 'customer')->created()->create(['external_id' => 'pay_test']);
        $original = $existing->refresh()->getRawOriginal();
        $data = $this->data();
        Http::fake(fn (Request $request) => Http::response($this->response($request)));
        try {
            $this->service()->create($account, $customer, $data);
            $this->fail('Expected external identifier collision.');
        } catch (ValidationException $exception) {
            $this->assertSame(409, $exception->status);
        }
        $this->assertSame($original, $existing->fresh()->getRawOriginal());
        $this->assertDatabaseHas('asaas_payments', [
            'external_reference' => $data['external_reference'], 'creation_status' => 'uncertain', 'external_id' => null,
        ]);
        Http::assertSentCount(1);
    }

    /** @return array{AsaasAccount, AsaasCustomer} */
    private function context(): array
    {
        $customer = AsaasCustomer::factory()->create(['external_id' => 'cus_test', 'status' => 'linked', 'linked_at' => now()]);
        $this->actingAs($customer->account->user);

        return [$customer->account, $customer];
    }

    private function data(): array
    {
        return ['external_reference' => (string) Str::uuid(), 'amount_cents' => 25000, 'due_date' => '2027-02-01'];
    }

    private function response(Request $request): array
    {
        return ['id' => 'pay_test', 'customer' => $request['customer'], 'value' => $request['value'],
            'dueDate' => $request['dueDate'], 'externalReference' => $request['externalReference'],
            'description' => $request['description'] ?? null, 'billingType' => 'PIX', 'status' => 'PENDING',
            'deleted' => false, 'invoiceUrl' => 'https://example.test/invoice'];
    }

    private function service(): AsaasPaymentService
    {
        return $this->app->make(AsaasPaymentService::class);
    }
}
