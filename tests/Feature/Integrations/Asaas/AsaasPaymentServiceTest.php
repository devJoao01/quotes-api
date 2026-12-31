<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Models\AsaasCustomer;
use App\Integrations\Asaas\Exceptions\AsaasRequestException;
use App\Integrations\Asaas\Payment\Models\AsaasPayment;
use App\Integrations\Asaas\Payment\Services\AsaasPaymentService;
use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AsaasPaymentServiceTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Asaas payment service tests require PostgreSQL in the testing environment.');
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

    public function test_creation_persists_claim_before_post_and_returns_created_payment_without_receipt(): void
    {
        [$account, $customer] = $this->ownedCustomer();
        $data = $this->input();
        $receipts = DB::table('receipts')->count();
        Http::fake(function (Request $request) use ($account, $customer, $data) {
            $claim = AsaasPayment::query()->where('external_reference', $data['external_reference'])->sole();
            $this->assertSame('creating', $claim->creation_status);
            $this->assertNotNull($claim->creation_started_at);
            $this->assertNull($claim->external_id);
            $this->assertTrue($claim->account->is($account));
            $this->assertTrue($claim->customer->is($customer));
            $this->assertSame('POST', $request->method());
            $this->assertSame('https://api-sandbox.asaas.com/v3/payments', $request->url());
            $this->assertTrue($request->hasHeader('access_token', 'fake-asaas-account-key'));
            $this->assertSame([
                'customer' => $customer->external_id, 'billingType' => 'PIX', 'value' => 0.29,
                'dueDate' => $data['due_date'], 'externalReference' => $data['external_reference'],
                'description' => $data['description'],
            ], $request->data());

            return Http::response($this->remote($customer, $data));
        });
        $payment = $this->service()->create($account, $customer, [...$data, 'customer' => 'cus_spoof', 'billingType' => 'BOLETO']);
        $payment->refresh();
        $this->assertSame('created', $payment->creation_status);
        $this->assertSame('pay_service123', $payment->external_id);
        $this->assertSame('PENDING', $payment->payment_status);
        $this->assertSame(29, $payment->amount_cents);
        $this->assertSame($data['due_date'], $payment->due_date->toDateString());
        $this->assertSame($data['description'], $payment->description);
        $this->assertSame($data['external_reference'], $payment->external_reference);
        $this->assertSame($receipts, DB::table('receipts')->count());
        Http::assertSentCount(1);
    }

    public function test_same_reference_and_payload_return_same_record_without_http(): void
    {
        [$account, $customer] = $this->ownedCustomer();
        $data = $this->input();
        Http::fake(['*' => Http::response($this->remote($customer, $data))]);
        $first = $this->service()->create($account, $customer, $data);
        $snapshot = $first->fresh()->getRawOriginal();
        $again = $this->service()->create($account, $customer, array_reverse($data, true));
        $this->assertTrue($first->is($again));
        $this->assertSame($snapshot, $again->fresh()->getRawOriginal());
        $this->assertSame(1, AsaasPayment::query()->where('external_reference', $data['external_reference'])->count());
        Http::assertSentCount(1);
    }

    #[DataProvider('optionalDescriptions')]
    public function test_optional_description_and_uuid_case_are_canonicalized(?string $description): void
    {
        [$account, $customer] = $this->ownedCustomer();
        $data = [...$this->input(), 'description' => $description];
        $requestData = $data;
        $requestData['external_reference'] = strtoupper($data['external_reference']);
        if ($description === null) {
            unset($requestData['description']);
        }
        Http::fake(['*' => Http::response($this->remote($customer, $data))]);
        $first = $this->service()->create($account, $customer, $requestData);
        $again = $this->service()->create($account, $customer, array_reverse($data, true));
        $this->assertTrue($first->is($again));
        $this->assertSame($data['external_reference'], $again->external_reference);
        $this->assertSame($description, $again->description);
        Http::assertSent(fn (Request $request): bool => $description === null
            ? ! array_key_exists('description', $request->data())
            : $request['description'] === $description);
        Http::assertSentCount(1);
    }

    public static function optionalDescriptions(): array
    {
        return [[null], [str_repeat('a', 500)]];
    }

    #[DataProvider('changedPayloads')]
    public function test_existing_reference_rejects_changed_payload_without_http(array $changes): void
    {
        [$account, $customer] = $this->ownedCustomer();
        $data = $this->input();
        $payment = AsaasPayment::factory()->for($account, 'account')->for($customer, 'customer')->created()->create($data);
        $snapshot = $payment->refresh()->getRawOriginal();
        $this->assertConflict($account, $customer, [...$data, ...$changes]);
        $this->assertSame($snapshot, $payment->fresh()->getRawOriginal());
        Http::assertNothingSent();
    }

    public static function changedPayloads(): array
    {
        return [[['amount_cents' => 30]], [['due_date' => '2027-01-16']], [['description' => 'Outro serviço']]];
    }

    public function test_same_reference_cannot_be_reused_for_another_owned_customer(): void
    {
        [$account, $customer] = $this->ownedCustomer();
        $otherClient = Client::factory()->for($account->user)->create(['document' => '11222333000181']);
        $otherCustomer = AsaasCustomer::factory()->for($account, 'account')->for($otherClient)->create([
            'status' => 'linked', 'external_id' => 'cus_other123', 'document' => $otherClient->document, 'linked_at' => now(),
        ]);
        $data = $this->input();
        $payment = AsaasPayment::factory()->for($account, 'account')->for($customer, 'customer')->created()->create($data);
        $snapshot = $payment->fresh()->getRawOriginal();
        $this->assertConflict($account, $otherCustomer, $data);
        $this->assertSame($snapshot, $payment->fresh()->getRawOriginal());
        $this->assertSame(1, AsaasPayment::query()->where('external_reference', $data['external_reference'])->count());
        Http::assertNothingSent();
    }

    #[DataProvider('blockedStates')]
    public function test_creating_and_uncertain_intents_block_another_post(string $state): void
    {
        [$account, $customer] = $this->ownedCustomer();
        $data = $this->input();
        $payment = AsaasPayment::factory()->for($account, 'account')->for($customer, 'customer')->{$state}()->create($data);
        $snapshot = $payment->refresh()->getRawOriginal();
        $this->assertConflict($account, $customer, $data);
        $this->assertSame($snapshot, $payment->fresh()->getRawOriginal());
        Http::assertNothingSent();
    }

    public static function blockedStates(): array
    {
        return [['creating'], ['uncertain']];
    }

    #[DataProvider('providerFailures')]
    public function test_failure_preserves_intent_and_controls_explicit_retry(string $failure, bool $unknown): void
    {
        [$account, $customer] = $this->ownedCustomer();
        $data = $this->input();
        $attempts = 0;
        Http::fake(function () use ($failure, &$attempts, $customer, $data) {
            $attempts++;
            if ($attempts > 1) {
                return Http::response($this->remote($customer, $data));
            }

            return match ($failure) {
                'connection' => Http::failedConnection(),
                'malformed' => Http::response('<html>invalid</html>'),
                default => Http::response([], (int) $failure),
            };
        });
        try {
            $this->service()->create($account, $customer, $data);
            $this->fail('Expected provider failure.');
        } catch (AsaasRequestException $exception) {
            $this->assertSame('create_payment', $exception->operation);
            $this->assertSame($unknown, $exception->outcomeUnknown);
        }
        $intent = AsaasPayment::query()->where('external_reference', $data['external_reference'])->sole();
        $this->assertSame($unknown ? 'uncertain' : 'pending', $intent->creation_status);
        $this->assertNull($intent->external_id);
        $this->assertNull($intent->payment_status);
        $this->assertSame(1, $attempts);
        if ($unknown) {
            $this->assertNotNull($intent->creation_started_at);
            $snapshot = $intent->getRawOriginal();
            $this->assertConflict($account, $customer, $data);
            $this->assertSame($snapshot, $intent->fresh()->getRawOriginal());
            $this->assertSame(1, $attempts);

            return;
        }

        $this->assertNull($intent->creation_started_at);
        $retried = $this->service()->create($account, $customer, $data);
        $this->assertTrue($intent->is($retried));
        $this->assertSame('created', $retried->creation_status);
        $this->assertSame($data['external_reference'], $retried->external_reference);
        $this->assertSame(2, $attempts);
    }

    public static function providerFailures(): array
    {
        return [['400', false], ['401', false], ['429', false], ['connection', true], ['500', true], ['malformed', true]];
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_input_does_not_reserve_intent_or_send_http(array $changes): void
    {
        [$account, $customer] = $this->ownedCustomer();
        $before = $account->payments()->count();
        try {
            $this->service()->create($account, $customer, [...$this->input(), ...$changes]);
            $this->fail('Expected validation failure.');
        } catch (ValidationException $exception) {
            $this->assertSame(422, $exception->status);
            $this->assertNotEmpty($exception->errors());
        }
        $this->assertSame($before, $account->payments()->count());
        Http::assertNothingSent();
    }

    public static function invalidInputs(): array
    {
        return [[['external_reference' => null]], [['external_reference' => 'invalid']],
            [['amount_cents' => 0]], [['amount_cents' => 1000000000000]], [['amount_cents' => '29']],
            [['amount_cents' => 29.0]], [['amount_cents' => true]], [['due_date' => '2027-02-30']],
            [['due_date' => '15/01/2027']], [['description' => str_repeat('a', 501)]]];
    }

    private function assertConflict(AsaasAccount $account, AsaasCustomer $customer, array $data): void
    {
        try {
            $this->service()->create($account, $customer, $data);
            $this->fail('Expected idempotency conflict.');
        } catch (ValidationException $exception) {
            $this->assertSame(409, $exception->status);
        }
    }

    /** @return array{AsaasAccount, AsaasCustomer} */
    private function ownedCustomer(): array
    {
        $user = User::factory()->create();
        $account = AsaasAccount::factory()->for($user)->create();
        $client = Client::factory()->for($user)->create(['document' => '24971563792']);
        $customer = AsaasCustomer::factory()->for($account, 'account')->for($client)->create([
            'status' => 'linked', 'external_id' => 'cus_service123', 'document' => $client->document, 'linked_at' => now(),
        ]);
        $this->actingAs($user);

        return [$account, $customer];
    }

    private function service(): AsaasPaymentService
    {
        return $this->app->make(AsaasPaymentService::class);
    }

    private function input(): array
    {
        return ['external_reference' => (string) Str::uuid(), 'amount_cents' => 29,
            'due_date' => '2027-01-15', 'description' => 'Serviço de pintura'];
    }

    private function remote(AsaasCustomer $customer, array $data): array
    {
        return ['id' => 'pay_service123', 'customer' => $customer->external_id, 'billingType' => 'PIX',
            'value' => $data['amount_cents'] / 100, 'dueDate' => $data['due_date'],
            'externalReference' => $data['external_reference'], 'description' => $data['description'],
            'status' => 'PENDING', 'invoiceUrl' => 'https://example.test/invoice', 'deleted' => false];
    }
}
