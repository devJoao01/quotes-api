<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Payment\Models\AsaasPayment;
use App\Integrations\Asaas\Payment\Services\AsaasPaymentCreationService;
use App\Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AsaasPaymentRecoveryTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Payment recovery tests require PostgreSQL in testing.');
        }
        $this->beginConfiguredDatabaseTransaction();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.asaas' => ['user_agent' => 'ServiceQuotesAPI', 'connect_timeout' => 5, 'timeout' => 20]]);
    }

    #[DataProvider('statuses')]
    public function test_recovery_links_existing_payment_with_one_get_and_replays_without_http(string $status): void
    {
        $payment = $this->payment();
        $receipts = DB::table('receipts')->count();
        $count = AsaasPayment::count();
        Http::fake(['*' => Http::response($this->listing([[...$this->remote($payment), 'status' => $status]]))]);
        $this->postJson($this->path($payment))->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.external_id', 'pay_0_recovery123')->assertJsonPath('data.creation_status', 'created')
            ->assertJsonPath('data.payment_status', $status)->assertJsonMissingPath('data.api_key');
        $this->postJson($this->path($payment))->assertOk()->assertJsonPath('data.payment_status', $status);
        $this->assertSame($count, AsaasPayment::count());
        $this->assertSame($receipts, DB::table('receipts')->count());
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request['externalReference'] === $payment->external_reference && (int) $request['limit'] === 2);
    }

    public static function statuses(): array
    {
        return [['PENDING'], ['RECEIVED'], ['CONFIRMED']];
    }

    public function test_authentication_and_ownership_are_enforced_before_http(): void
    {
        $this->postJson(route('asaas.payments.recover', ['asaasAccount' => 1, 'asaasPayment' => 1], false))->assertUnauthorized();
        $payment = $this->payment();
        $other = AsaasAccount::factory()->for($payment->account->user)->create(['environment' => 'production']);
        $this->postJson(route('asaas.payments.recover', ['asaasAccount' => $other, 'asaasPayment' => $payment], false))->assertNotFound();
        Sanctum::actingAs(User::factory()->create());
        $this->postJson($this->path($payment))->assertNotFound();
        Sanctum::actingAs($payment->account->user);
        $client = $payment->customer->client;
        $client->user()->associate(User::factory()->create());
        $client->save();
        $this->postJson($this->path($payment))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_missing_or_duplicate_results_preserve_the_uncertain_intent(): void
    {
        $payment = $this->payment();
        $snapshot = $payment->getRawOriginal();
        Http::fakeSequence()->push($this->listing([]))->push($this->listing([$this->remote($payment), $this->remote($payment)]));
        $this->postJson($this->path($payment))->assertStatus(409);
        $this->assertSame($snapshot, $payment->fresh()->getRawOriginal());
        $this->postJson($this->path($payment))->assertStatus(503);
        $this->assertSame($snapshot, $payment->fresh()->getRawOriginal());
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
    }

    #[DataProvider('mismatches')]
    public function test_mismatched_remote_payment_is_not_linked(string $field, mixed $value, int $status): void
    {
        $payment = $this->payment();
        $snapshot = $payment->getRawOriginal();
        Http::fake(['*' => Http::response($this->listing([[...$this->remote($payment), $field => $value]]))]);
        $this->postJson($this->path($payment))->assertStatus($status);
        $this->assertSame($snapshot, $payment->fresh()->getRawOriginal());
        Http::assertSentCount(1);
    }

    public static function mismatches(): array
    {
        return [['customer', 'cus_other', 409], ['value', 11, 409], ['dueDate', '2027-02-01', 409],
            ['deleted', true, 409], ['billingType', 'BOLETO', 503],
            ['externalReference', '24d68e83-6f7a-4f6d-a6ba-389f56251d94', 503]];
    }

    public function test_only_stale_creating_attempts_can_be_recovered(): void
    {
        $payment = $this->payment();
        $payment->update(['creation_status' => 'pending']);
        $this->postJson($this->path($payment))->assertStatus(409);
        $payment->update(['creation_status' => 'creating', 'creation_started_at' => now()]);
        $this->postJson($this->path($payment))->assertStatus(409);
        Http::assertNothingSent();
        $payment->update(['creation_started_at' => now()->subMinutes(6)]);
        Http::fake(['*' => Http::response($this->listing([$this->remote($payment)]))]);
        $this->postJson($this->path($payment))->assertOk()->assertJsonPath('data.creation_status', 'created');
        Http::assertSentCount(1);
    }

    public function test_provider_id_collision_does_not_modify_either_local_payment(): void
    {
        $payment = $this->payment();
        $existing = AsaasPayment::factory()->created()->for($payment->account, 'account')
            ->create(['external_id' => 'pay_0_recovery123'])->refresh();
        $snapshot = $payment->getRawOriginal();
        $existingSnapshot = $existing->getRawOriginal();
        Http::fake(['*' => Http::response($this->listing([$this->remote($payment)]))]);
        $this->postJson($this->path($payment))->assertStatus(409);
        $this->assertSame($snapshot, $payment->fresh()->getRawOriginal());
        $this->assertSame($existingSnapshot, $existing->fresh()->getRawOriginal());
        Http::assertSentCount(1);
    }

    public function test_disconnected_account_and_provider_failure_preserve_the_intent(): void
    {
        $payment = $this->payment();
        $snapshot = $payment->getRawOriginal();
        Http::fake(['*' => Http::response([], 503)]);
        $this->postJson($this->path($payment))->assertStatus(503);
        $this->assertSame($snapshot, $payment->fresh()->getRawOriginal());
        $payment->account->update(['api_key' => null, 'disconnected_at' => now()]);
        $this->postJson($this->path($payment))->assertUnprocessable();
        $this->assertSame($snapshot, $payment->fresh()->getRawOriginal());
        Http::assertSentCount(1);
    }

    #[DataProvider('contextChanges')]
    public function test_context_changes_during_get_abort_recovery(string $change, int $status): void
    {
        $payment = $this->payment();
        Http::fake(function () use ($payment, $change) {
            $remote = $this->remote($payment);
            match ($change) {
                'connection' => $payment->account->update(['connection_version' => (string) Str::uuid()]),
                'document' => $payment->customer->client->update(['document' => 'changed']),
                'customer' => $payment->customer->update(['external_id' => 'cus_changed']),
                'intent' => $payment->update(['amount_cents' => 1200]),
            };

            return Http::response($this->listing([$remote]));
        });
        $this->postJson($this->path($payment))->assertStatus($status);
        $this->assertNull($payment->fresh()->external_id);
        $this->assertSame('uncertain', $payment->fresh()->creation_status);
        Http::assertSentCount(1);
    }

    public static function contextChanges(): array
    {
        return [['connection', 422], ['document', 409], ['customer', 409], ['intent', 409]];
    }

    public function test_concurrent_completion_does_not_regress_a_newer_webhook_status(): void
    {
        $payment = $this->payment();
        Http::fake(function () use ($payment) {
            $remote = $this->remote($payment);
            AsaasPayment::whereKey($payment->id)->update([
                'external_id' => $remote['id'], 'creation_status' => 'created', 'payment_status' => 'RECEIVED',
            ]);

            return Http::response($this->listing([$remote]));
        });
        $this->postJson($this->path($payment))->assertOk()->assertJsonPath('data.payment_status', 'RECEIVED');
        Http::assertSentCount(1);
    }

    public function test_late_original_completion_preserves_the_recovered_payment_status(): void
    {
        $payment = $this->payment();
        $payment->update(['creation_status' => 'creating', 'creation_started_at' => now()->subMinutes(6)]);
        $original = $payment->fresh(['account', 'customer']);
        Http::fake(['*' => Http::response($this->listing([$this->remote($payment)]))]);
        $this->postJson($this->path($payment))->assertOk();
        $payment->refresh()->update(['payment_status' => 'RECEIVED']);
        $result = app(AsaasPaymentCreationService::class)->complete($original, [
            'external_id' => 'pay_0_recovery123', 'customer_external_id' => $payment->customer->external_id,
            'external_reference' => $payment->external_reference, 'amount_cents' => $payment->amount_cents,
            'due_date' => $payment->due_date->format('Y-m-d'), 'billing_type' => 'PIX',
            'payment_status' => 'PENDING', 'deleted' => false,
        ]);
        $this->assertSame('RECEIVED', $result->payment_status);
        Http::assertSentCount(1);
    }

    private function payment(): AsaasPayment
    {
        $payment = AsaasPayment::factory()->uncertain()->create(['amount_cents' => 1000, 'due_date' => '2027-01-05']);
        $payment->refresh()->load(['account', 'customer.client']);
        Sanctum::actingAs($payment->account->user);

        return $payment;
    }

    private function path(AsaasPayment $payment): string
    {
        return route('asaas.payments.recover', ['asaasAccount' => $payment->asaas_account_id, 'asaasPayment' => $payment], false);
    }

    private function remote(AsaasPayment $payment): array
    {
        return ['id' => 'pay_0_recovery123', 'customer' => $payment->customer->external_id,
            'externalReference' => $payment->external_reference, 'billingType' => 'PIX',
            'value' => $payment->amount_cents / 100, 'dueDate' => $payment->due_date->format('Y-m-d'),
            'status' => 'PENDING', 'deleted' => false];
    }

    private function listing(array $payments): array
    {
        return ['object' => 'list', 'data' => $payments, 'hasMore' => false,
            'totalCount' => count($payments), 'offset' => 0, 'limit' => 2];
    }
}
