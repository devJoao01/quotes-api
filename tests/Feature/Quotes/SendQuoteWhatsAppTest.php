<?php

declare(strict_types=1);

namespace Tests\Feature\Quotes;

use App\Integrations\WhatsApp\Contracts\WhatsAppSenderContract;
use App\Integrations\WhatsApp\Exceptions\WhatsAppSendException;
use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Quotes\Jobs\SendQuoteWhatsApp;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteVersion;
use App\Modules\Quotes\Repositories\Contracts\QuoteRepositoryContract;
use App\Modules\Quotes\Repositories\QuoteRepository;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class SendQuoteWhatsAppTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    private User $user;

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Quote tests require PostgreSQL in the testing environment.');
        }

        $this->beginConfiguredDatabaseTransaction();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        Sanctum::actingAs($this->user);
        Http::preventStrayRequests();
        Queue::fake();
        config(['quotes.whatsapp.enabled' => false]);
    }

    public function test_manual_link_generation_does_not_dispatch_a_message(): void
    {
        $version = $this->draft();
        $this->postJson('/api/v1/quotes/'.$version->quote_id.'/send')
            ->assertOk()->assertJsonPath('data.whatsapp_queued', false);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_disabled_integration_preserves_the_draft(): void
    {
        $version = $this->draft();
        $this->postJson('/api/v1/quotes/'.$version->quote_id.'/send', $this->sendPayload())
            ->assertUnprocessable()->assertJsonPath('errors.send_whatsapp.0', __('quotes.whatsapp_disabled'));
        $this->assertSame('draft', $version->fresh()->status);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_contact_permission_must_be_confirmed(): void
    {
        $version = $this->draft();
        config(['quotes.whatsapp.enabled' => true]);
        $this->postJson('/api/v1/quotes/'.$version->quote_id.'/send', ['send_whatsapp' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('whatsapp_opt_in');
        $this->assertSame('draft', $version->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_local_link_is_not_queued_for_a_customer(): void
    {
        $version = $this->draft();
        config(['quotes.whatsapp.enabled' => true, 'quotes.whatsapp.pdf_template' => 'orcamento_teste']);
        URL::forceRootUrl('http://localhost:8082');
        $this->postJson('/api/v1/quotes/'.$version->quote_id.'/send', $this->sendPayload())
            ->assertUnprocessable()->assertJsonPath('errors.send_whatsapp.0', __('quotes.whatsapp_public_link_required'));
        $this->assertSame('draft', $version->fresh()->status);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_requested_send_queues_an_encrypted_snapshot_job_after_commit(): void
    {
        $version = $this->draft();
        $version->quote->client->update(['name' => 'Outro nome', 'phone' => '41988881234']);
        $this->enableSending();
        $response = $this->postJson('/api/v1/quotes/'.$version->quote_id.'/send', $this->sendPayload())
            ->assertOk()->assertJsonPath('data.whatsapp_queued', true);

        Queue::assertPushed(SendQuoteWhatsApp::class, function (SendQuoteWhatsApp $job) use ($version, $response): bool {
            return $job instanceof ShouldBeEncrypted && $job->afterCommit === true
                && $job->connection === null && $job->queue === 'whatsapp' && $job->tries === 1
                && $job->recipient === '5541999991234' && $job->clientName === 'Cliente snapshot'
                && $job->quoteNumber === $version->quote->number
                && $job->quoteVersionId === $version->id
                && $job->approvalUrl === $response->json('data.approval_url')
                && $job->pdfUrl === $response->json('data.pdf_url')
                && $job->expiresAt === $response->json('data.expires_at')
                && $job->template === 'orcamento_disponivel_pdf' && $job->language === 'pt_BR';
        });
        Queue::assertPushed(SendQuoteWhatsApp::class, 1);
        Http::assertNothingSent();
        $this->assertSame('sent', $version->fresh()->status);
    }

    public function test_missing_snapshot_phone_does_not_send_or_advance_the_draft(): void
    {
        $version = $this->draft();
        $version->update(['client_snapshot' => ['name' => 'Cliente snapshot', 'phone' => null]]);
        $this->enableSending();
        $this->postJson('/api/v1/quotes/'.$version->quote_id.'/send', $this->sendPayload())
            ->assertUnprocessable()->assertJsonValidationErrors('phone');
        $this->assertSame('draft', $version->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_missing_pdf_template_rolls_back_without_queuing_an_incompatible_message(): void
    {
        $version = $this->draft()->refresh();
        $attributes = $version->getAttributes();
        $this->enableSending();
        config(['quotes.whatsapp.pdf_template' => null]);

        $this->postJson('/api/v1/quotes/'.$version->quote_id.'/send', $this->sendPayload())
            ->assertUnprocessable()->assertJsonPath('errors.send_whatsapp.0', __('quotes.whatsapp_pdf_template_required'))
            ->assertJsonMissingPath('data.pdf_url');

        $this->assertSame($attributes, $version->fresh()->getAttributes());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_both_links_in_the_queued_job_are_signed_for_the_same_version_and_expiration(): void
    {
        $version = $this->draft();
        $this->enableSending();
        $response = $this->postJson('/api/v1/quotes/'.$version->quote_id.'/send', $this->sendPayload())->assertOk();

        foreach (['approval_url', 'pdf_url'] as $field) {
            $url = $response->json('data.'.$field);
            $this->assertTrue(URL::hasValidSignature(\Illuminate\Http\Request::create($url)));
            parse_str(parse_url($url, PHP_URL_QUERY), $parameters);
            $this->assertSame((string) $version->id, $parameters['version']);
            $this->assertSame(strtotime($response->json('data.expires_at')), (int) $parameters['expires']);
        }
    }

    public function test_legacy_job_without_pdf_preserves_its_three_parameter_template(): void
    {
        $this->enableSending();
        $job = new SendQuoteWhatsApp('5541999991234', 'Cliente', 'QUO-LEGACY', 'https://example.test/approval',
            now()->addHour()->toIso8601String(), 'orcamento_disponivel', 'pt_BR');
        $sender = Mockery::mock(WhatsAppSenderContract::class);
        $sender->shouldReceive('sendTemplate')->once()->with('5541999991234', 'orcamento_disponivel', 'pt_BR', [
            'Cliente', 'QUO-LEGACY', 'https://example.test/approval',
        ])->andReturn('legacy-message');

        $job->handle($sender);
        Http::assertNothingSent();
    }

    public function test_marking_failure_rolls_back_and_does_not_leave_a_job_committed(): void
    {
        $version = $this->draft();
        $this->enableSending();
        $repository = Mockery::mock(QuoteRepository::class)->makePartial();
        $repository->shouldReceive('markAsSent')->once()->andThrow(new RuntimeException('Simulated marking failure'));
        $this->instance(QuoteRepositoryContract::class, $repository);
        $this->withoutExceptionHandling();
        try {
            $this->postJson('/api/v1/quotes/'.$version->quote_id.'/send', $this->sendPayload());
            $this->fail('Expected rollback.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated marking failure', $exception->getMessage());
        }
        $this->assertSame('draft', $version->fresh()->status);
        Http::assertNothingSent();
        Queue::assertNothingPushed();
    }

    public function test_job_sends_the_expected_template_through_the_real_adapter_with_fake_http(): void
    {
        Log::spy();
        $this->enableSending();
        config(['services.whatsapp' => [
            'access_token' => 'fake-job-token', 'phone_number_id' => '123456789', 'graph_version' => 'v23.0',
        ]]);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'fake-job-message']]])]);
        $job = $this->job();
        $job->handle($this->app->make(WhatsAppSenderContract::class));
        Http::assertSent(fn (Request $request): bool => $request['to'] === '5541999991234'
            && $request['template']['name'] === 'orcamento_disponivel_pdf'
            && $request['template']['language']['code'] === 'pt_BR'
            && array_column($request['template']['components'][0]['parameters'], 'text') === [
                'Cliente snapshot', 'QUO-TEST', 'https://quotes.example.test/approval',
                'https://quotes.example.test/shared-pdf',
            ]);
        Http::assertSentCount(1);
        Log::shouldHaveReceived('info')->with('quotes.whatsapp.processing', [
            'quote_version_id' => 123, 'quote_number' => 'QUO-TEST',
        ])->once();
        Log::shouldHaveReceived('info')->with('quotes.whatsapp.accepted', [
            'quote_version_id' => 123, 'quote_number' => 'QUO-TEST', 'provider_message_id' => 'fake-job-message',
        ])->once();
        Log::shouldNotHaveReceived('error');
    }

    public function test_failure_callback_logs_only_safe_identifiers_and_exception_type(): void
    {
        Log::spy();
        $exception = new RuntimeException('secret-token https://example.test/?signature=secret 5541999991234');
        $this->job()->failed($exception);

        Log::shouldHaveReceived('error')->once()->with('quotes.whatsapp.failed', [
            'quote_version_id' => 123, 'quote_number' => 'QUO-TEST', 'error_type' => RuntimeException::class,
        ]);
        Log::shouldNotHaveReceived('info');
        Http::assertNothingSent();
    }

    public function test_failure_callback_handles_jobs_without_version_id_and_without_exception(): void
    {
        Log::spy();
        $job = new SendQuoteWhatsApp('5541999991234', 'Cliente', 'QUO-LEGACY', 'https://example.test',
            now()->addHour()->toIso8601String(), 'orcamento_disponivel', 'pt_BR');
        $job->failed(null);

        Log::shouldHaveReceived('error')->once()->with('quotes.whatsapp.failed', [
            'quote_version_id' => null, 'quote_number' => 'QUO-LEGACY', 'error_type' => null,
        ]);
    }

    public function test_expired_or_disabled_job_does_not_call_the_sender(): void
    {
        $sender = Mockery::mock(WhatsAppSenderContract::class);
        $sender->shouldNotReceive('sendTemplate');
        foreach ([false, true] as $enabled) {
            config(['quotes.whatsapp.enabled' => $enabled]);
            try {
                $expiresAt = $enabled ? now()->subMinute() : now()->addDay();
                $this->job($expiresAt->toIso8601String())->handle($sender);
                $this->fail('Expected blocked job.');
            } catch (LogicException) {
                Http::assertNothingSent();
            }
        }
    }

    public function test_job_propagates_failure_without_silently_claiming_delivery(): void
    {
        Log::spy();
        $this->enableSending();
        $sender = Mockery::mock(WhatsAppSenderContract::class);
        $sender->shouldReceive('sendTemplate')->once()->andThrow(new WhatsAppSendException(429, 130429));
        try {
            $this->job()->handle($sender);
            $this->fail('Expected sender failure.');
        } catch (WhatsAppSendException $exception) {
            $this->assertSame(429, $exception->httpStatus);
        }
        Log::shouldNotHaveReceived('info', ['quotes.whatsapp.accepted', Mockery::any()]);
    }

    private function draft(): QuoteVersion
    {
        return QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($this->user)))->create([
            'client_snapshot' => ['name' => 'Cliente snapshot', 'phone' => '41999991234'],
        ]);
    }

    private function enableSending(): void
    {
        config(['quotes.whatsapp.enabled' => true, 'quotes.whatsapp.pdf_template' => 'orcamento_disponivel_pdf']);
        URL::forceRootUrl('https://quotes.example.test');
        URL::forceScheme('https');
    }

    private function sendPayload(): array
    {
        return ['send_whatsapp' => true, 'whatsapp_opt_in' => true];
    }

    private function job(?string $expiresAt = null): SendQuoteWhatsApp
    {
        return new SendQuoteWhatsApp(
            '5541999991234', 'Cliente snapshot', 'QUO-TEST', 'https://quotes.example.test/approval',
            $expiresAt ?? now()->addDay()->toIso8601String(), 'orcamento_disponivel_pdf', 'pt_BR',
            123, 'https://quotes.example.test/shared-pdf',
        );
    }
}
