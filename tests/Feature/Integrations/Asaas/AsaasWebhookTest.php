<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Webhook\Jobs\ProcessAsaasWebhook;
use App\Integrations\Asaas\Webhook\Services\AsaasWebhookService;
use App\Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AsaasWebhookTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Asaas webhook tests require PostgreSQL in testing.');
        }
        $this->beginConfiguredDatabaseTransaction();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_token_generation_requires_authentication_and_account_ownership(): void
    {
        $account = AsaasAccount::factory()->create();
        $this->postJson($this->tokenPath($account))->assertUnauthorized();
        Sanctum::actingAs(User::factory()->create());
        $this->postJson($this->tokenPath($account))->assertNotFound();
        $this->assertNull($account->fresh()->webhook_token);
        Http::assertNothingSent();
    }

    public function test_token_is_random_hashed_hidden_and_rotatable(): void
    {
        $account = AsaasAccount::factory()->create();
        Sanctum::actingAs($account->user);
        $first = $this->postJson($this->tokenPath($account))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $token = $first->json('data.token');
        $this->assertSame(64, strlen($token));
        $this->assertTrue(Hash::check($token, $account->fresh()->webhook_token));
        $this->assertNotSame($token, $account->fresh()->getRawOriginal('webhook_token'));
        $this->assertArrayNotHasKey('webhook_token', $account->fresh()->toArray());
        $this->assertSame($this->path($account), $first->json('data.webhook_path'));
        $this->assertSame(AsaasWebhookService::EVENTS, $first->json('data.events'));
        $second = $this->postJson($this->tokenPath($account))->assertOk()->json('data.token');
        $this->assertNotSame($token, $second);
        $this->assertFalse(Hash::check($token, $account->fresh()->webhook_token));
        $this->assertTrue(Hash::check($second, $account->fresh()->webhook_token));
        $this->getJson(route('asaas.accounts.index', [], false))->assertJsonMissingPath('data.0.webhook_token');
        Http::assertNothingSent();
    }

    #[DataProvider('invalidTokens')]
    public function test_bad_webhook_authentication_is_rejected_before_body_validation(?string $token): void
    {
        $account = $this->account();
        $headers = $token === null ? [] : ['asaas-access-token' => $token];
        Sanctum::actingAs($account->user);
        $this->postJson($this->path($account), [], $headers)->assertUnauthorized();
        $this->assertSame(0, $account->webhookEvents()->count());
        Http::assertNothingSent();
    }

    public static function invalidTokens(): array
    {
        return [[null], [''], ['fake-key'], [str_repeat('b', 64)], [str_repeat('a', 63)], [str_repeat('a', 65)]];
    }

    public function test_event_is_durable_before_ack_and_duplicate_does_not_enqueue_again(): void
    {
        $account = $this->account();
        $payload = $this->payload();
        $jobsBefore = DB::table('jobs')->count();
        $this->postJson($this->path($account), $payload, $this->headers())->assertOk()->assertExactJson(['received' => true]);
        $event = $account->webhookEvents()->sole();
        $this->assertSame($payload['id'], $event->external_id);
        $this->assertSame('pending', $event->status);
        $this->assertSame(0, $event->attempts);
        $this->assertSame($jobsBefore + 1, DB::table('jobs')->count());
        $job = DB::table('jobs')->where('queue', 'asaas-webhooks')->orderByDesc('id')->first();
        $this->assertStringContainsString('ProcessAsaasWebhook', $job->payload);
        $this->assertStringNotContainsString('private-customer-data', $job->payload);
        $this->assertStringNotContainsString('fake-asaas-account-key', $job->payload);
        $this->assertStringNotContainsString(str_repeat('a', 64), $job->payload);
        $this->assertArrayNotHasKey('payload', $event->getAttributes());
        $this->postJson($this->path($account), $payload, $this->headers())->assertOk();
        $this->assertSame(1, $account->webhookEvents()->count());
        $this->assertSame($jobsBefore + 1, DB::table('jobs')->count());
        Http::assertNothingSent();
    }

    public function test_webhook_accepts_payment_ids_with_additional_underscores(): void
    {
        Bus::fake();
        $account = $this->account();
        $payload = $this->payload();
        $payload['event'] = 'PAYMENT_CREATED';
        $payload['payment']['id'] = 'pay_0_sandbox123';

        $this->postJson($this->path($account), $payload, $this->headers())->assertOk();
        $this->assertSame('pay_0_sandbox123', $account->webhookEvents()->sole()->payment_external_id);
        Bus::assertDispatched(ProcessAsaasWebhook::class);
        Http::assertNothingSent();
    }

    public function test_identical_provider_event_ids_are_isolated_by_account(): void
    {
        Bus::fake();
        $first = $this->account();
        $second = $this->account();
        foreach ([$first, $second] as $account) {
            $this->postJson($this->path($account), $this->payload(), $this->headers())->assertOk();
            $this->assertSame(1, $account->webhookEvents()->count());
        }
        Bus::assertDispatchedTimes(ProcessAsaasWebhook::class, 2);
    }

    public function test_token_of_a_different_account_is_not_accepted(): void
    {
        $account = $this->account();
        $other = AsaasAccount::factory()->create();
        Sanctum::actingAs($other->user);
        $token = app(AsaasWebhookService::class)->rotateToken($other);
        $this->postJson($this->path($account), $this->payload(), ['asaas-access-token' => $token])->assertUnauthorized();
        $this->assertSame(0, $account->webhookEvents()->count());
    }

    #[DataProvider('invalidPayloads')]
    public function test_invalid_payload_is_not_persisted_or_queued(array $changes): void
    {
        Bus::fake();
        $account = $this->account();
        $this->postJson($this->path($account), [...$this->payload(), ...$changes], $this->headers())->assertUnprocessable();
        $this->assertSame(0, $account->webhookEvents()->count());
        Bus::assertNothingDispatched();
    }

    public static function invalidPayloads(): array
    {
        return [[['id' => null]], [['id' => str_repeat('a', 256)]], [['event' => null]], [['event' => 'invalid-event']],
            [['payment' => null]], [['payment' => []]], [['payment' => ['id' => '../pay']]]];
    }

    public function test_unsupported_event_is_acknowledged_and_ignored_without_queue(): void
    {
        Bus::fake();
        $account = $this->account();
        $this->postJson($this->path($account), ['id' => 'evt_other', 'event' => 'TRANSFER_CREATED'], $this->headers())->assertOk();
        $event = $account->webhookEvents()->sole();
        $this->assertSame('ignored', $event->status);
        $this->assertNotNull($event->processed_at);
        Bus::assertNothingDispatched();
    }

    public function test_queue_failure_rolls_back_event_before_response(): void
    {
        $account = $this->account();
        Bus::partialMock()->shouldReceive('dispatch')->once()->andThrow(new RuntimeException('Simulated queue failure.'));
        $this->withoutExceptionHandling();
        try {
            $this->postJson($this->path($account), $this->payload(), $this->headers());
            $this->fail('Expected dispatch failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated queue failure.', $exception->getMessage());
        }
        $this->assertSame(0, $account->webhookEvents()->count());
    }

    public function test_disconnect_revokes_the_webhook_token(): void
    {
        $account = $this->account();
        Sanctum::actingAs($account->user);
        $this->deleteJson(route('asaas.accounts.destroy', ['asaasAccount' => $account], false))->assertOk();
        $this->assertNull($account->fresh()->webhook_token);
        $this->postJson($this->path($account), $this->payload(), $this->headers())->assertUnauthorized();
        $this->postJson($this->tokenPath($account))->assertUnprocessable();
    }

    private function account(): AsaasAccount
    {
        $account = AsaasAccount::factory()->create();
        $account->forceFill(['webhook_token' => str_repeat('a', 64)])->save();

        return $account;
    }

    private function payload(): array
    {
        return ['id' => 'evt_example&123456', 'event' => 'PAYMENT_RECEIVED', 'payment' => [
            'id' => 'pay_test', 'externalReference' => (string) Str::uuid(), 'customerName' => 'private-customer-data',
        ]];
    }

    private function path(AsaasAccount $account): string
    {
        return route('asaas.webhook.receive', ['asaasAccount' => $account], false);
    }

    private function tokenPath(AsaasAccount $account): string
    {
        return route('asaas.webhook.token', ['asaasAccount' => $account], false);
    }

    private function headers(): array
    {
        return ['asaas-access-token' => str_repeat('a', 64)];
    }
}
