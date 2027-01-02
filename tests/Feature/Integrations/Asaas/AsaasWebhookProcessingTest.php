<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use App\Integrations\Asaas\Exceptions\AsaasRequestException;
use App\Integrations\Asaas\Payment\Models\AsaasPayment;
use App\Integrations\Asaas\Webhook\Jobs\ProcessAsaasWebhook;
use App\Integrations\Asaas\Webhook\Models\AsaasWebhookEvent;
use App\Integrations\Asaas\Webhook\Services\AsaasWebhookProcessor;
use App\Modules\Auth\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AsaasWebhookProcessingTest extends TestCase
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
        config(['services.asaas' => [
            'base_url' => 'https://api-sandbox.asaas.com/v3', 'api_key' => 'fake-global-key',
            'user_agent' => 'ServiceQuotesAPI', 'connect_timeout' => 5, 'timeout' => 20,
        ]]);
    }

    #[DataProvider('providerStatuses')]
    public function test_current_provider_status_is_saved_with_event_without_creating_receipts(string $status): void
    {
        [$payment, $event] = $this->context();
        $receipts = DB::table('receipts')->count();
        Http::fake(['*' => Http::response($this->remote($payment, $status))]);
        $this->process($event);
        $this->assertSame($status, $payment->fresh()->payment_status);
        $this->assertSame('processed', $event->fresh()->status);
        $this->assertSame(1, $event->fresh()->attempts);
        $this->assertNotNull($event->fresh()->processed_at);
        $this->assertSame($receipts, DB::table('receipts')->count());
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->hasHeader('access_token', 'fake-asaas-account-key')
            && $request->url() === 'https://api-sandbox.asaas.com/v3/payments/'.$payment->external_id);
        Http::assertSentCount(1);
        Http::fake();
        $this->process($event);
        Http::assertNothingSent();
        $this->assertSame(1, $event->fresh()->attempts);
    }

    public static function providerStatuses(): array
    {
        return [['PENDING'], ['CONFIRMED'], ['RECEIVED'], ['OVERDUE'], ['REFUNDED'], ['RECEIVED_IN_CASH']];
    }

    public function test_old_event_does_not_override_the_current_provider_state(): void
    {
        [$payment, $event] = $this->context();
        $payment->update(['payment_status' => 'RECEIVED']);
        $event->update(['event' => 'PAYMENT_CREATED']);
        Http::fake(['*' => Http::response($this->remote($payment, 'RECEIVED'))]);
        $this->process($event);
        $this->assertSame('RECEIVED', $payment->fresh()->payment_status);
        $this->assertSame('processed', $event->fresh()->status);
    }

    public function test_deleted_payment_is_represented_without_being_marked_received(): void
    {
        [$payment, $event] = $this->context();
        $event->update(['event' => 'PAYMENT_DELETED']);
        Http::fake(['*' => Http::response([...$this->remote($payment, 'PENDING'), 'deleted' => true])]);
        $this->process($event);
        $this->assertSame('DELETED', $payment->fresh()->payment_status);
        $this->assertSame('processed', $event->fresh()->status);
    }

    #[DataProvider('remoteMismatches')]
    public function test_remote_mismatch_preserves_local_payment_and_retryable_event(array $changes): void
    {
        [$payment, $event] = $this->context();
        $before = $payment->refresh()->getRawOriginal();
        Http::fake(['*' => Http::response([...$this->remote($payment, 'RECEIVED'), ...$changes])]);
        try {
            $this->process($event);
            $this->fail('Expected mismatched remote payment rejection.');
        } catch (RuntimeException) {
            $this->assertSame($before, $payment->fresh()->getRawOriginal());
            $this->assertSame('pending', $event->fresh()->status);
            $this->assertSame('processing_failed', $event->fresh()->last_error);
        }
    }

    public static function remoteMismatches(): array
    {
        return [[['customer' => 'cus_other']], [['externalReference' => (string) Str::uuid()]],
            [['value' => 99999999]], [['dueDate' => '2028-01-01']]];
    }

    public function test_transient_provider_failure_can_be_retried_and_final_failure_is_recorded(): void
    {
        [$payment, $event] = $this->context();
        Http::fake(['*' => Http::sequence()
            ->push(['errors' => [['description' => 'private-body']]], 503)
            ->push($this->remote($payment, 'RECEIVED'))]);
        try {
            $this->process($event);
            $this->fail('Expected provider failure.');
        } catch (AsaasRequestException) {
            $this->assertSame('pending', $event->fresh()->status);
            $this->assertSame('unavailable', $event->fresh()->last_error);
            $this->assertSame(1, $event->fresh()->attempts);
        }
        $job = new ProcessAsaasWebhook($event->id, $payment->asaas_account_id);
        $job->failed(new RuntimeException('private-body'));
        $this->assertSame('error', $event->fresh()->status);
        $this->assertSame('processing_failed', $event->fresh()->last_error);
        $this->process($event);
        $this->assertSame('processed', $event->fresh()->status);
        $this->assertSame(2, $event->fresh()->attempts);
        $this->assertNull($event->fresh()->last_error);
    }

    public function test_foreign_external_payment_is_not_queried_or_updated(): void
    {
        [$payment] = $this->context();
        $event = AsaasWebhookEvent::factory()->create(['payment_external_id' => $payment->external_id]);
        $this->process($event);
        $this->assertSame('ignored', $event->fresh()->status);
        $this->assertSame('PENDING', $payment->fresh()->payment_status);
        Http::assertNothingSent();
    }

    #[DataProvider('creationRaceReferences')]
    public function test_event_that_arrives_before_creation_finalization_remains_retryable(bool $withReference): void
    {
        [$payment, $event] = $this->context();
        if (! $withReference) {
            $event->update(['payment_reference' => null]);
        }
        $payment->update(['creation_status' => 'creating', 'external_id' => null]);
        try {
            $this->process($event);
            $this->fail('Expected unfinished creation to remain retryable.');
        } catch (RuntimeException) {
            $this->assertSame('pending', $event->fresh()->status);
        }
        Http::assertNothingSent();
        $payment->update(['creation_status' => 'created', 'external_id' => $event->payment_external_id]);
        Http::fake(['*' => Http::response($this->remote($payment, 'RECEIVED'))]);
        $this->process($event);
        $this->assertSame('processed', $event->fresh()->status);
    }

    public static function creationRaceReferences(): array
    {
        return [[true], [false]];
    }

    #[DataProvider('contextChanges')]
    public function test_changed_context_during_lookup_blocks_status_update(string $change): void
    {
        [$payment, $event] = $this->context();
        Http::fake(function () use ($payment, $change) {
            $response = $this->remote($payment, 'RECEIVED');
            match ($change) {
                'rotation' => $payment->account->update(['connection_version' => (string) Str::uuid()]),
                'disconnected' => $payment->account->update(['api_key' => null, 'disconnected_at' => now()]),
                'customer' => $payment->customer->update(['external_id' => 'cus_other']),
                'owner' => $payment->customer->client->user()->associate(User::factory()->create())->save(),
                'status' => $payment->update(['payment_status' => 'REFUNDED']),
            };

            return Http::response($response);
        });
        try {
            $this->process($event);
            $this->fail('Expected changed context rejection.');
        } catch (RuntimeException) {
            $this->assertNotSame('RECEIVED', $payment->fresh()->payment_status);
            $this->assertSame('pending', $event->fresh()->status);
        }
    }

    public static function contextChanges(): array
    {
        return [['rotation'], ['disconnected'], ['customer'], ['owner'], ['status']];
    }

    public function test_local_failure_rolls_back_payment_and_processed_marker_together(): void
    {
        [$payment, $event] = $this->context();
        Event::listen('eloquent.updating: '.AsaasWebhookEvent::class, function (AsaasWebhookEvent $current): void {
            if ($current->status === 'processed') {
                throw new RuntimeException('Simulated finalization failure.');
            }
        });
        Http::fake(['*' => Http::response($this->remote($payment, 'RECEIVED'))]);
        try {
            $this->process($event);
            $this->fail('Expected finalization failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated finalization failure.', $exception->getMessage());
        }
        $this->assertSame('PENDING', $payment->fresh()->payment_status);
        $this->assertSame('pending', $event->fresh()->status);
        $this->assertNull($event->fresh()->processed_at);
    }

    public function test_native_job_lock_serializes_jobs_for_the_same_account(): void
    {
        [$payment, $event] = $this->context();
        $job = (new ProcessAsaasWebhook($event->id, $payment->asaas_account_id))->withFakeQueueInteractions();
        $this->assertSame('asaas_webhooks', $job->connection);
        $this->assertSame('asaas-webhooks', $job->queue);
        $middleware = $job->middleware()[0];
        $lock = Cache::lock($middleware->getLockKey($job), 60);
        $this->assertTrue($lock->get());
        try {
            $middleware->handle($job, function (): void {
                $this->fail('An overlapping job must be released instead of processed.');
            });
            $job->assertReleased(5);
        } finally {
            $lock->release();
        }
        Http::assertNothingSent();
    }

    /** @return array{AsaasPayment, AsaasWebhookEvent} */
    private function context(): array
    {
        $payment = AsaasPayment::factory()->created()->create()->refresh();
        $event = AsaasWebhookEvent::factory()->for($payment->account, 'account')->create([
            'payment_external_id' => $payment->external_id,
            'payment_reference' => $payment->external_reference,
        ]);

        return [$payment, $event];
    }

    private function process(AsaasWebhookEvent $event): void
    {
        (new ProcessAsaasWebhook($event->id, $event->asaas_account_id))->handle(app(AsaasWebhookProcessor::class));
    }

    private function remote(AsaasPayment $payment, string $status): array
    {
        return ['id' => $payment->external_id, 'customer' => $payment->customer->external_id,
            'externalReference' => $payment->external_reference, 'value' => $payment->amount_cents / 100,
            'dueDate' => $payment->due_date->format('Y-m-d'), 'billingType' => 'PIX', 'status' => $status, 'deleted' => false];
    }
}
