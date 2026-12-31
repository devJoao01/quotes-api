<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Payment\Models\AsaasPayment;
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

class AsaasPaymentQrCodeHttpTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Payment HTTP tests require PostgreSQL in testing.');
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

    #[DataProvider('payableStatuses')]
    public function test_qr_uses_owned_account_and_returns_only_safe_fields_without_writes(string $status): void
    {
        $payment = $this->ownedPayment();
        $payment->update(['payment_status' => $status, 'due_date' => today()->subDay()]);
        $payment->refresh();
        $before = $payment->getRawOriginal();
        $receipts = DB::table('receipts')->count();
        Http::fake([
            '*/payments/'.$payment->external_id => Http::response($this->remote($payment)),
            '*/pixQrCode' => Http::response([...$this->qr(), 'extra' => 'not-exposed']),
        ]);

        $response = $this->getJson($this->path($payment).'?api_key=fake-poison&external_id=pay_poison')
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['message' => __('asaas.payment_qr_consulted'), 'data' => [
                'payment_id' => $payment->id, 'encoded_image' => 'aW1hZ2U=', 'payload' => 'pix-copy-paste',
                'expires_at' => '2027-01-15 23:59:59',
            ]]);
        $this->assertStringNotContainsString('fake-asaas-account-key', $response->getContent());
        $this->assertSame($before, $payment->fresh()->getRawOriginal());
        $this->assertSame($receipts, DB::table('receipts')->count());
        Http::assertSentInOrder([
            fn (Request $request): bool => $request->method() === 'GET'
                && $request->url() === 'https://api-sandbox.asaas.com/v3/payments/'.$payment->external_id
                && $request->hasHeader('access_token', 'fake-asaas-account-key') && $request->body() === '',
            fn (Request $request): bool => $request->method() === 'GET'
                && $request->url() === 'https://api-sandbox.asaas.com/v3/payments/'.$payment->external_id.'/pixQrCode'
                && $request->hasHeader('access_token', 'fake-asaas-account-key') && $request->body() === '',
        ]);
        Http::assertSentCount(2);
    }

    public static function payableStatuses(): array
    {
        return [['PENDING'], ['OVERDUE']];
    }

    #[DataProvider('remoteConflicts')]
    public function test_remote_mismatch_or_non_payable_status_blocks_qr(array $changes): void
    {
        $payment = $this->ownedPayment();
        $before = $payment->getRawOriginal();
        Http::fake(['*/payments/'.$payment->external_id => Http::response([...$this->remote($payment), ...$changes])]);

        $this->getJson($this->path($payment))->assertConflict()->assertJsonValidationErrors('payment');
        $this->assertSame($before, $payment->fresh()->getRawOriginal());
        Http::assertSentCount(1);
    }

    public static function remoteConflicts(): array
    {
        return [[['customer' => 'cus_other']], [['externalReference' => (string) Str::uuid()]],
            [['value' => 999.99]], [['dueDate' => '2028-01-01']], [['deleted' => true]],
            [['status' => 'RECEIVED']], [['status' => 'CONFIRMED']], [['status' => 'REFUNDED']]];
    }

    #[DataProvider('localConflicts')]
    public function test_unavailable_local_context_never_sends_http(string $change): void
    {
        $payment = $this->ownedPayment();
        match ($change) {
            'pending' => $payment->update(['creation_status' => 'pending', 'external_id' => null]),
            'uncertain' => $payment->update(['creation_status' => 'uncertain', 'external_id' => null]),
            'paid' => $payment->update(['payment_status' => 'RECEIVED']),
            'unlinked' => $payment->customer->update(['status' => 'pending']),
            'document' => $payment->customer->client->update(['document' => 'changed']),
        };

        $this->getJson($this->path($payment))->assertConflict();
        Http::assertNothingSent();
    }

    public static function localConflicts(): array
    {
        return [['pending'], ['uncertain'], ['paid'], ['unlinked'], ['document']];
    }

    public function test_disconnected_account_cannot_return_a_qr(): void
    {
        $payment = $this->ownedPayment();
        $payment->account->update(['api_key' => null, 'disconnected_at' => now()]);
        $this->getJson($this->path($payment))->assertUnprocessable()->assertJsonValidationErrors('asaas_account');
        Http::assertNothingSent();
    }

    #[DataProvider('changedContexts')]
    public function test_context_changes_during_either_http_call_prevent_qr_disclosure(string $change, int $stage): void
    {
        $payment = $this->ownedPayment();
        $calls = 0;
        Http::fake(function () use ($payment, $change, $stage, &$calls) {
            $calls++;
            if ($calls === $stage) {
                match ($change) {
                    'rotation' => $payment->account->update(['connection_version' => (string) Str::uuid()]),
                    'customer' => $payment->customer->update(['external_id' => 'cus_other']),
                    'ownership' => $payment->customer->client->user()->associate(User::factory()->create())->save(),
                    'amount' => $payment->update(['amount_cents' => 999]),
                };
            }

            return Http::response($calls === 1 ? $this->remote($payment) : $this->qr());
        });
        $response = $this->getJson($this->path($payment));
        $this->assertContains($response->status(), [404, 409, 422]);
        $response->assertJsonMissingPath('data.payload')->assertJsonMissingPath('data.encoded_image');
        Http::assertSentCount($stage);
    }

    public static function changedContexts(): array
    {
        return [['rotation', 1], ['rotation', 2], ['customer', 1], ['customer', 2],
            ['ownership', 1], ['ownership', 2], ['amount', 1], ['amount', 2]];
    }

    public function test_foreign_payment_and_mismatched_parent_are_hidden(): void
    {
        $payment = $this->ownedPayment();
        $otherAccount = AsaasAccount::factory()->for($payment->account->user)->create(['environment' => 'production']);
        $this->getJson(route('asaas.payments.pix-qr-code', ['asaasAccount' => $otherAccount, 'asaasPayment' => $payment], false))->assertNotFound();
        Sanctum::actingAs(User::factory()->create());
        $this->getJson($this->path($payment))->assertNotFound();
        Http::assertNothingSent();
    }

    #[DataProvider('providerFailures')]
    public function test_provider_failures_are_sanitized_and_do_not_change_payment(string $failure, int $stage, int $expected): void
    {
        $payment = $this->ownedPayment();
        $before = $payment->getRawOriginal();
        $calls = 0;
        Http::fake(function () use ($payment, $failure, $stage, &$calls) {
            $calls++;
            if ($calls !== $stage) {
                return Http::response($this->remote($payment));
            }

            return match ($failure) {
                'connection' => Http::failedConnection(),
                'malformed' => Http::response('<html>private-content</html>'),
                default => Http::response(['errors' => [['code' => 'invalid_object', 'description' => 'private-content']]], (int) $failure),
            };
        });
        $response = $this->getJson($this->path($payment))->assertStatus($expected)->assertJsonMissingPath('data.payload');
        $this->assertStringNotContainsString('private-content', $response->getContent());
        $this->assertSame($before, $payment->fresh()->getRawOriginal());
        $this->assertSame($stage, $calls);
    }

    public static function providerFailures(): array
    {
        return [['404', 1, 409], ['404', 2, 503], ['401', 1, 422], ['500', 1, 503],
            ['connection', 2, 503], ['malformed', 2, 503]];
    }

    private function ownedPayment(): AsaasPayment
    {
        $payment = AsaasPayment::factory()->created()->create()->refresh();
        Sanctum::actingAs($payment->account->user);

        return $payment;
    }

    private function path(AsaasPayment $payment): string
    {
        return route('asaas.payments.pix-qr-code', ['asaasAccount' => $payment->account, 'asaasPayment' => $payment], false);
    }

    private function remote(AsaasPayment $payment): array
    {
        return ['id' => $payment->external_id, 'customer' => $payment->customer->external_id, 'value' => $payment->amount_cents / 100,
            'dueDate' => $payment->due_date->format('Y-m-d'), 'externalReference' => $payment->external_reference,
            'billingType' => 'PIX', 'status' => $payment->payment_status, 'deleted' => false];
    }

    private function qr(): array
    {
        return ['encodedImage' => 'aW1hZ2U=', 'payload' => 'pix-copy-paste', 'expirationDate' => '2027-01-15 23:59:59'];
    }
}
