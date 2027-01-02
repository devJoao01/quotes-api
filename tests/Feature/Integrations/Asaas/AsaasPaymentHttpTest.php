<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Models\AsaasCustomer;
use App\Integrations\Asaas\Payment\Models\AsaasPayment;
use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AsaasPaymentHttpTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Payment HTTP tests require PostgreSQL in the testing environment.');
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

    public function test_all_three_routes_require_authentication_without_http(): void
    {
        $this->postJson($this->storePath(1, 1), $this->input())->assertUnauthorized();
        $this->getJson($this->paymentPath(1, 1))->assertUnauthorized();
        $this->getJson($this->paymentPath(1, 1).'/pix-qr-code')->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_creation_returns_the_local_resource_and_replay_does_not_send_http(): void
    {
        [$account, $customer] = $this->context();
        $data = $this->input();
        Http::fake(fn (Request $request) => Http::response($this->remote($customer, $data)));

        $first = $this->postJson($this->storePath($account->id, $customer->client_id), $data)
            ->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
        $payment = AsaasPayment::query()->where('external_reference', $data['external_reference'])->sole();
        $first->assertJsonPath('data.id', $payment->id)
            ->assertJsonPath('data.asaas_account_id', $account->id)
            ->assertJsonPath('data.asaas_customer_id', $customer->id)
            ->assertJsonPath('data.external_reference', $data['external_reference'])
            ->assertJsonPath('data.external_id', 'pay_http123')
            ->assertJsonPath('data.amount_cents', 29)
            ->assertJsonPath('data.due_date', $data['due_date'])
            ->assertJsonPath('data.description', $data['description'])
            ->assertJsonPath('data.creation_status', 'created')
            ->assertJsonPath('data.payment_status', 'PENDING');
        $this->assertEqualsCanonicalizing([
            'id', 'asaas_account_id', 'asaas_customer_id', 'external_reference', 'external_id',
            'amount_cents', 'due_date', 'description', 'creation_status', 'payment_status',
            'creation_started_at', 'created_at', 'updated_at',
        ], array_keys($first->json('data')));
        foreach (['creation_started_at', 'created_at', 'updated_at'] as $attribute) {
            $this->assertSame($payment->{$attribute}->getTimestamp(), CarbonImmutable::parse($first->json('data.'.$attribute))->getTimestamp());
        }
        Http::assertSent(function (Request $request) use ($customer, $data): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://api-sandbox.asaas.com/v3/payments'
                && $request->hasHeader('access_token', 'fake-asaas-account-key')
                && $request->data() === [
                    'customer' => $customer->external_id, 'billingType' => 'PIX', 'value' => 0.29,
                    'dueDate' => $data['due_date'], 'externalReference' => $data['external_reference'],
                    'description' => $data['description'],
                ];
        });
        Http::assertSentCount(1);
        $snapshot = $payment->refresh()->getRawOriginal();
        Http::fake();

        $replay = $this->postJson($this->storePath($account->id, $customer->client_id), $data)
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame($first->json('data'), $replay->json('data'));
        $this->assertSame($snapshot, $payment->fresh()->getRawOriginal());
        $this->assertSame(1, AsaasPayment::query()->where('external_reference', $data['external_reference'])->count());
        Http::assertNothingSent();
    }

    public function test_description_can_be_omitted(): void
    {
        [$account, $customer] = $this->context();
        $data = $this->input();
        unset($data['description']);
        Http::fake(fn () => Http::response($this->remote($customer, $data)));

        $this->postJson($this->storePath($account->id, $customer->client_id), $data)
            ->assertCreated()->assertJsonPath('data.description', null);
        Http::assertSent(fn (Request $request): bool => ! array_key_exists('description', $request->data()));
        Http::assertSentCount(1);
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_payload_is_rejected_without_reservation_or_http(array $changes, string $field): void
    {
        [$account, $customer] = $this->context();
        $before = $account->payments()->count();
        $this->postJson($this->storePath($account->id, $customer->client_id), [...$this->input(), ...$changes])
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame($before, $account->payments()->count());
        Http::assertNothingSent();
    }

    public static function invalidInputs(): array
    {
        return [
            [['external_reference' => null], 'external_reference'],
            [['external_reference' => 'invalid'], 'external_reference'],
            [['amount_cents' => null], 'amount_cents'],
            [['amount_cents' => 0], 'amount_cents'],
            [['amount_cents' => -1], 'amount_cents'],
            [['amount_cents' => '29'], 'amount_cents'],
            [['amount_cents' => 29.5], 'amount_cents'],
            [['amount_cents' => true], 'amount_cents'],
            [['amount_cents' => 1000000000000], 'amount_cents'],
            [['due_date' => null], 'due_date'],
            [['due_date' => '2027-02-30'], 'due_date'],
            [['due_date' => '15/01/2027'], 'due_date'],
            [['description' => str_repeat('a', 501)], 'description'],
            [['description' => ['invalid']], 'description'],
        ];
    }

    public function test_missing_local_customer_link_returns_conflict_without_http(): void
    {
        [$account] = $this->context();
        $client = Client::factory()->for($account->user)->create();
        $data = $this->input();
        $this->postJson($this->storePath($account->id, $client->id), $data)->assertConflict();
        $this->assertDatabaseMissing('asaas_payments', ['external_reference' => $data['external_reference']]);
        $this->assertDatabaseMissing('asaas_customers', ['asaas_account_id' => $account->id, 'client_id' => $client->id]);
        Http::assertNothingSent();
    }

    public function test_foreign_account_and_client_are_hidden_before_payload_validation(): void
    {
        [$account, $customer] = $this->context();
        $foreignAccount = AsaasAccount::factory()->create();
        $foreignClient = Client::factory()->create();
        $unownedClient = Client::factory()->create(['user_id' => null]);
        $this->postJson($this->storePath($foreignAccount->id, $customer->client_id), [])->assertNotFound();
        $this->postJson($this->storePath($account->id, $foreignClient->id), [])->assertNotFound();
        $this->postJson($this->storePath($account->id, $unownedClient->id), [])->assertNotFound();
        Http::assertNothingSent();
    }

    #[DataProvider('changedPayloads')]
    public function test_reference_with_changed_payload_returns_conflict(array $changes): void
    {
        [$account, $customer] = $this->context();
        $data = $this->input();
        $payment = AsaasPayment::factory()->for($account, 'account')->for($customer, 'customer')->created()->create($data);
        $snapshot = $payment->refresh()->getRawOriginal();
        $this->postJson($this->storePath($account->id, $customer->client_id), [...$data, ...$changes])->assertConflict();
        $this->assertSame($snapshot, $payment->fresh()->getRawOriginal());
        Http::assertNothingSent();
    }

    public static function changedPayloads(): array
    {
        return [[['amount_cents' => 30]], [['due_date' => '2027-01-16']], [['description' => 'Outro serviço']]];
    }

    public function test_reference_reserved_by_another_account_returns_conflict(): void
    {
        [$account, $customer] = $this->context();
        $data = $this->input();
        $foreign = AsaasPayment::factory()->created()->create($data);
        $snapshot = $foreign->refresh()->getRawOriginal();
        $this->postJson($this->storePath($account->id, $customer->client_id), $data)->assertConflict();
        $this->assertSame($snapshot, $foreign->fresh()->getRawOriginal());
        $this->assertSame(1, AsaasPayment::query()->where('external_reference', $data['external_reference'])->count());
        Http::assertNothingSent();
    }

    #[DataProvider('blockedStates')]
    public function test_in_flight_or_uncertain_payment_cannot_be_posted_again(string $state): void
    {
        [$account, $customer] = $this->context();
        $data = $this->input();
        $payment = AsaasPayment::factory()->for($account, 'account')->for($customer, 'customer')->{$state}()->create($data);
        $snapshot = $payment->refresh()->getRawOriginal();
        $this->postJson($this->storePath($account->id, $customer->client_id), $data)->assertConflict();
        $this->assertSame($snapshot, $payment->fresh()->getRawOriginal());
        Http::assertNothingSent();
    }

    public static function blockedStates(): array
    {
        return [['creating'], ['uncertain']];
    }

    #[DataProvider('providerFailures')]
    public function test_provider_failure_is_sanitized_and_preserves_the_local_intent(string $failure, int $status, string $state): void
    {
        [$account, $customer] = $this->context();
        $data = $this->input();
        Http::fake(fn () => match ($failure) {
            'connection' => Http::failedConnection(),
            'malformed' => Http::response('private-provider-description'),
            default => Http::response(['errors' => [['description' => 'private-provider-description']]], (int) $failure),
        });
        $response = $this->postJson($this->storePath($account->id, $customer->client_id), $data)
            ->assertStatus($status)->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString('private-provider-description', $response->getContent());
        $this->assertStringNotContainsString('fake-asaas-account-key', $response->getContent());
        $payment = AsaasPayment::query()->where('external_reference', $data['external_reference'])->sole();
        $this->assertSame($state, $payment->creation_status);
        $this->assertNull($payment->external_id);
        $this->assertNull($payment->payment_status);
        Http::assertSentCount(1);
    }

    public static function providerFailures(): array
    {
        return [
            ['400', 503, 'pending'], ['401', 422, 'pending'], ['429', 503, 'pending'],
            ['500', 503, 'uncertain'], ['connection', 503, 'uncertain'], ['malformed', 503, 'uncertain'],
        ];
    }

    #[DataProvider('localStates')]
    public function test_get_returns_local_payment_even_when_account_is_disconnected(string $state): void
    {
        [$account, $customer] = $this->context();
        $payment = AsaasPayment::factory()->for($account, 'account')->for($customer, 'customer')
            ->create(['creation_status' => $state]);
        $account->update(['api_key' => null, 'disconnected_at' => now()]);
        $snapshot = $payment->refresh()->getRawOriginal();
        $this->getJson($this->paymentPath($account->id, $payment->id))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.id', $payment->id)
            ->assertJsonPath('data.creation_status', $state)
            ->assertJsonPath('data.external_id', null)
            ->assertJsonPath('data.due_date', $payment->due_date->toDateString());
        $this->assertSame($snapshot, $payment->fresh()->getRawOriginal());
        Http::assertNothingSent();
    }

    public static function localStates(): array
    {
        return [['pending'], ['uncertain']];
    }

    public function test_get_and_qr_hide_foreign_accounts_and_payments_from_other_accounts(): void
    {
        [$account, $customer] = $this->context();
        $payment = AsaasPayment::factory()->for($account, 'account')->for($customer, 'customer')->created()->create();
        $otherAccount = AsaasAccount::factory()->for($account->user)->create(['environment' => 'production']);
        $foreign = AsaasPayment::factory()->created()->create();
        foreach (['', '/pix-qr-code'] as $suffix) {
            $this->getJson($this->paymentPath($foreign->asaas_account_id, $foreign->id).$suffix)->assertNotFound();
            $this->getJson($this->paymentPath($account->id, $foreign->id).$suffix)->assertNotFound();
            $this->getJson($this->paymentPath($otherAccount->id, $payment->id).$suffix)->assertNotFound();
        }
        Http::assertNothingSent();
    }

    /** @return array{AsaasAccount, AsaasCustomer} */
    private function context(): array
    {
        $user = User::factory()->create();
        $account = AsaasAccount::factory()->for($user)->create();
        $client = Client::factory()->for($user)->create(['document' => '24971563792']);
        $customer = AsaasCustomer::factory()->for($account, 'account')->for($client)->create([
            'status' => 'linked', 'external_id' => 'cus_http123', 'document' => $client->document, 'linked_at' => now(),
        ]);
        Sanctum::actingAs($user);

        return [$account, $customer];
    }

    private function input(): array
    {
        return ['external_reference' => (string) Str::uuid(), 'amount_cents' => 29,
            'due_date' => '2027-01-15', 'description' => 'Serviço de pintura'];
    }

    private function remote(AsaasCustomer $customer, array $data): array
    {
        return ['id' => 'pay_http123', 'customer' => $customer->external_id, 'billingType' => 'PIX',
            'value' => $data['amount_cents'] / 100, 'dueDate' => $data['due_date'],
            'externalReference' => $data['external_reference'], 'description' => $data['description'] ?? null,
            'status' => 'PENDING', 'deleted' => false];
    }

    private function storePath(int $accountId, int $clientId): string
    {
        return '/api/v1/integrations/asaas/accounts/'.$accountId.'/clients/'.$clientId.'/payments';
    }

    private function paymentPath(int $accountId, int $paymentId): string
    {
        return '/api/v1/integrations/asaas/accounts/'.$accountId.'/payments/'.$paymentId;
    }
}
