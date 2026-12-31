<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Account\Services\AsaasAccountService;
use App\Integrations\Asaas\Services\AsaasClientFactory;
use App\Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AsaasAccountConnectionTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    private const string PATH = '/api/v1/integrations/asaas/accounts';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config([
            'services.asaas.api_key' => null,
            'services.asaas.user_agent' => 'ServiceQuotesAPI',
            'services.asaas.connect_timeout' => 5,
            'services.asaas.timeout' => 20,
        ]);
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Asaas connection tests require PostgreSQL in the testing environment.');
        }
        $this->beginConfiguredDatabaseTransaction();
    }

    public function test_routes_require_authentication_without_contacting_asaas(): void
    {
        $this->getJson(self::PATH)->assertUnauthorized();
        $this->postJson(self::PATH, $this->credentials())->assertUnauthorized();
        $this->deleteJson(self::PATH.'/1')->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_connect_verifies_key_encrypts_it_and_does_not_expose_it(): void
    {
        $user = User::factory()->create();
        $headers = ['Authorization' => 'Bearer '.$user->createToken('asaas-connect')->plainTextToken];
        Http::fake(['api-sandbox.asaas.com/v3/myAccount/accountNumber' => Http::response($this->identity())]);

        $response = $this->postJson(self::PATH, [...$this->credentials(), 'user_id' => 999], $headers)
            ->assertCreated()->assertJsonPath('data.environment', 'sandbox')
            ->assertJsonPath('data.connected', true)->assertHeader('Cache-Control', 'no-store, private');

        $connection = $user->asaasAccounts()->sole();
        $this->assertSame('fake-professional-key', $connection->api_key);
        $this->assertNotSame('fake-professional-key', $connection->getRawOriginal('api_key'));
        $this->assertArrayNotHasKey('api_key', $connection->toArray());
        $this->assertStringNotContainsString('fake-professional-key', $response->getContent());
        $this->assertSame(['id', 'environment', 'connected', 'verified_at', 'disconnected_at'], array_keys($response->json('data')));
        $this->getJson(self::PATH, $headers)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $connection->id);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->hasHeader('access_token', 'fake-professional-key'));
        Http::assertSentCount(1);
    }

    public function test_each_professional_only_lists_and_disconnects_their_own_account(): void
    {
        $owner = User::factory()->create();
        $other = AsaasAccount::factory()->create();
        $owned = AsaasAccount::factory()->for($owner)->create();
        Sanctum::actingAs($owner);

        $this->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $owned->id);
        $this->deleteJson(self::PATH.'/'.$other->id)->assertNotFound();
        $this->assertNotNull($other->fresh()->api_key);
        $this->deleteJson(self::PATH.'/'.$owned->id)->assertOk();
        $this->assertNull($owned->fresh()->api_key);
        $this->assertNotNull($owned->fresh()->disconnected_at);
        $this->deleteJson(self::PATH.'/'.$owned->id)->assertOk();
        $this->getJson(self::PATH)->assertJsonPath('data.0.connected', false);
        Http::assertNothingSent();
    }

    public function test_rotation_and_reconnection_keep_the_same_identity_and_record(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        Http::fake(['api-sandbox.asaas.com/*' => Http::response($this->identity())]);

        $id = $this->postJson(self::PATH, $this->credentials())->assertCreated()->json('data.id');
        $this->postJson(self::PATH, $this->credentials('fake-rotated-key'))->assertOk()->assertJsonPath('data.id', $id);
        $this->assertSame('fake-rotated-key', AsaasAccount::query()->findOrFail($id)->api_key);
        $this->deleteJson(self::PATH.'/'.$id)->assertOk();
        $this->postJson(self::PATH, $this->credentials('fake-reconnected-key'))
            ->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.connected', true);
        $this->assertSame(1, $user->asaasAccounts()->count());
        Http::assertSentCount(3);
    }

    public function test_replacing_the_account_identity_is_rejected_without_changing_the_stored_key(): void
    {
        $connection = AsaasAccount::factory()->create();
        Sanctum::actingAs($connection->user);
        Http::fake(['api-sandbox.asaas.com/*' => Http::response($this->identity())]);

        $this->postJson(self::PATH, $this->credentials('fake-other-account-key'))->assertUnprocessable()->assertJsonValidationErrors('api_key');
        $this->assertSame('fake-asaas-account-key', $connection->fresh()->api_key);
    }

    public function test_the_same_external_account_cannot_be_claimed_by_two_professionals(): void
    {
        AsaasAccount::factory()->create(['agency' => '0001', 'account' => '6541', 'account_digit' => '5']);
        $other = User::factory()->create();
        Sanctum::actingAs($other);
        Http::fake(['api-sandbox.asaas.com/*' => Http::response($this->identity())]);

        $this->postJson(self::PATH, $this->credentials())->assertUnprocessable()->assertJsonValidationErrors('api_key');
        $this->assertSame(0, $other->asaasAccounts()->count());
    }

    #[DataProvider('connectionStates')]
    public function test_disconnect_during_remote_verification_prevents_a_pending_connect_from_reactivating_it(bool $alreadyDisconnected): void
    {
        $connection = AsaasAccount::factory()->create(['agency' => '0001', 'account' => '6541', 'account_digit' => '5']);
        if ($alreadyDisconnected) {
            $this->app->make(AsaasAccountService::class)->disconnect($connection);
        }
        Sanctum::actingAs($connection->user);
        Http::fake(function () use ($connection) {
            $this->app->make(AsaasAccountService::class)->disconnect($connection);

            return Http::response($this->identity());
        });

        $this->postJson(self::PATH, $this->credentials())->assertUnprocessable()->assertJsonValidationErrors('api_key');
        $this->assertNull($connection->fresh()->api_key);
        $this->assertNotNull($connection->fresh()->disconnected_at);
    }

    public static function connectionStates(): array
    {
        return ['connected' => [false], 'already disconnected' => [true]];
    }

    public function test_a_previously_resolved_gateway_cannot_send_after_disconnection(): void
    {
        $connection = AsaasAccount::factory()->create();
        $gateway = $this->app->make(AsaasClientFactory::class)->customer($connection);
        $this->app->make(AsaasAccountService::class)->disconnect($connection);

        try {
            $gateway->find('cus_test');
            $this->fail('Expected a disconnected gateway to fail before sending.');
        } catch (LogicException) {
            Http::assertNothingSent();
        }
    }

    public function test_a_stale_model_cannot_resolve_a_gateway_after_disconnection(): void
    {
        $connection = AsaasAccount::factory()->create();
        $this->app->make(AsaasAccountService::class)->disconnect($connection);
        $this->expectException(LogicException::class);
        $this->app->make(AsaasClientFactory::class)->customer($connection);
    }

    public function test_sandbox_and_production_have_separate_connections_and_credentials(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        Http::fake([
            'api-sandbox.asaas.com/*' => Http::response($this->identity()),
            'api.asaas.com/*' => Http::response($this->identity()),
        ]);

        $this->postJson(self::PATH, $this->credentials())->assertCreated();
        $this->postJson(self::PATH, ['environment' => 'production', 'api_key' => 'fake-production-key'])->assertCreated();
        $this->assertSame(2, $user->asaasAccounts()->count());
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://api.asaas.com/')
            && $request->hasHeader('access_token', 'fake-production-key'));
    }

    #[DataProvider('invalidCredentials')]
    public function test_invalid_input_never_contacts_the_provider(array $data, string $field): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->postJson(self::PATH, $data)->assertUnprocessable()->assertJsonValidationErrors($field);
        Http::assertNothingSent();
    }

    public static function invalidCredentials(): array
    {
        return [
            'missing key' => [['environment' => 'sandbox'], 'api_key'],
            'unknown environment' => [['environment' => 'other', 'api_key' => 'fake-key'], 'environment'],
            'url cannot be supplied as environment' => [['environment' => 'https://example.test', 'api_key' => 'fake-key'], 'environment'],
            'leading space is not trimmed' => [['environment' => 'sandbox', 'api_key' => ' fake-key'], 'api_key'],
            'trailing space is not trimmed' => [['environment' => 'sandbox', 'api_key' => 'fake-key '], 'api_key'],
            'header injection' => [['environment' => 'sandbox', 'api_key' => "fake-key\r\nX-Test: value"], 'api_key'],
            'wrong type' => [['environment' => 'sandbox', 'api_key' => ['fake-key']], 'api_key'],
        ];
    }

    #[DataProvider('providerFailures')]
    public function test_external_failures_do_not_persist_credentials_or_expose_provider_details(int $status, int $expected): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        Http::fake(['api-sandbox.asaas.com/*' => Http::response(['secret' => 'fake-professional-key'], $status)]);

        $response = $this->postJson(self::PATH, $this->credentials())->assertStatus($expected);
        $this->assertStringNotContainsString('fake-professional-key', $response->getContent());
        $this->assertSame(0, $user->asaasAccounts()->count());
        Http::assertSentCount(1);
    }

    public static function providerFailures(): array
    {
        return ['unauthorized' => [401, 422], 'forbidden' => [403, 422], 'unavailable' => [500, 503], 'redirect' => [302, 503], 'malformed success' => [200, 503]];
    }

    private function credentials(string $key = 'fake-professional-key'): array
    {
        return ['environment' => 'sandbox', 'api_key' => $key];
    }

    private function identity(): array
    {
        return ['agency' => '0001', 'account' => '6541', 'accountDigit' => '5'];
    }
}
