<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Exceptions\AsaasConnectionChangedException;
use App\Integrations\Asaas\Payment\Contracts\PaymentGatewayContract;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AsaasPaymentTransportTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Payment transport tests require PostgreSQL in testing.');
        }

        $this->beginConfiguredDatabaseTransaction();
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.asaas' => [
            'base_url' => 'https://api-sandbox.asaas.com/v3', 'api_key' => 'fake-global-key',
            'user_agent' => 'ServiceQuotesAPI', 'connect_timeout' => 5, 'timeout' => 20,
        ]]);
        Http::preventStrayRequests();
        Http::fake(['*/payments/*' => Http::response([], 404)]);
    }

    public function test_contract_requires_an_explicit_account(): void
    {
        $this->expectException(LogicException::class);
        $this->app->make(PaymentGatewayContract::class);
    }

    public function test_accounts_keep_credentials_and_environments_isolated(): void
    {
        $settings = config('services.asaas');
        $first = $this->gateway(AsaasAccount::factory()->create(['api_key' => 'fake-first-key']));
        $second = $this->gateway(AsaasAccount::factory()->create([
            'api_key' => 'fake-second-key', 'environment' => 'production',
        ]));
        $this->assertNull($first->find('pay_first'));
        $this->assertNull($second->find('pay_second'));
        $this->assertNull($first->find('pay_again'));

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api-sandbox.asaas.com/v3/payments/pay_first'
            && $request->hasHeader('access_token', 'fake-first-key'));
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.asaas.com/v3/payments/pay_second'
            && $request->hasHeader('access_token', 'fake-second-key'));
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api-sandbox.asaas.com/v3/payments/pay_again'
            && $request->hasHeader('access_token', 'fake-first-key'));
        Http::assertSentCount(3);
        $this->assertSame($settings, config('services.asaas'));
    }

    public function test_disconnected_account_cannot_use_the_global_key(): void
    {
        $account = AsaasAccount::factory()->create(['api_key' => null, 'disconnected_at' => now()]);
        try {
            $this->gateway($account);
            $this->fail('Disconnected accounts must not resolve a payment gateway.');
        } catch (LogicException) {
            Http::assertNothingSent();
        }
    }

    #[DataProvider('connectionChanges')]
    public function test_resolved_gateway_blocks_stale_connections(string $change): void
    {
        $account = AsaasAccount::factory()->create();
        $gateway = $this->gateway($account);
        if ($change === 'deleted') {
            $account->delete();
        }
        if ($change === 'disconnected') {
            $account->update(['api_key' => null, 'disconnected_at' => now()]);
        }
        if ($change === 'rotated') {
            $account->update(['api_key' => 'fake-rotated-key', 'connection_version' => (string) Str::uuid()]);
        }
        try {
            $gateway->find('pay_stale');
            $this->fail('Stale connections must be blocked before sending.');
        } catch (AsaasConnectionChangedException) {
            Http::assertNothingSent();
        }
        if ($change !== 'rotated') {
            return;
        }
        $this->assertNull($this->gateway($account)->find('pay_fresh'));
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('access_token', 'fake-rotated-key'));
        Http::assertSentCount(1);
    }

    public static function connectionChanges(): array
    {
        return ['deleted' => ['deleted'], 'disconnected' => ['disconnected'], 'rotated' => ['rotated']];
    }

    private function gateway(AsaasAccount $account): PaymentGatewayContract
    {
        return $this->app->make(PaymentGatewayContract::class, ['account' => $account]);
    }
}
