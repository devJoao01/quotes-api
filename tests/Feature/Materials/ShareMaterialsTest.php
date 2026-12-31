<?php

declare(strict_types=1);

namespace Tests\Feature\Materials;

use App\Integrations\WhatsApp\Contracts\WhatsAppSenderContract;
use App\Modules\Materials\Models\QuoteMaterial;
use App\Modules\Materials\Services\MaterialsService;
use App\Modules\Quotes\Jobs\SendQuoteWhatsApp;
use App\Modules\Quotes\Models\QuoteCancellation;
use App\Modules\Quotes\Models\QuoteVersion;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShareMaterialsTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Queue::fake();
        config(['quotes.whatsapp.enabled' => false, 'quotes.whatsapp.pdf_template' => null, 'quotes.whatsapp.materials_template' => null]);
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Materials sharing tests require PostgreSQL in the testing environment.');
        }
        $this->beginConfiguredDatabaseTransaction();
    }

    private function draft(bool $withMaterials = true): QuoteVersion
    {
        $version = QuoteVersion::factory()->create(['client_snapshot' => ['name' => 'Cliente histórico', 'phone' => '41999991234']]);
        if ($withMaterials) {
            QuoteMaterial::factory()->for($version->quote)->create(['name' => 'Pincel largo', 'quantity' => '2.50']);
        }

        return $version;
    }

    private function send(QuoteVersion $version, array $payload = []): TestResponse
    {
        return $this->postJson('/api/v1/quotes/'.$version->quote_id.'/send', $payload, [
            'Authorization' => 'Bearer '.$version->quote->client->user->createToken('materials-sharing')->plainTextToken,
        ]);
    }

    private function link(QuoteVersion $version, ?int $versionId = null): string
    {
        return URL::temporarySignedRoute('quotes.materials.shared-pdf', now()->addHour(), [
            'quote' => $version->quote_id, 'version' => $versionId ?? $version->id,
        ]);
    }

    private function enableSending(): void
    {
        config(['quotes.whatsapp.enabled' => true, 'quotes.whatsapp.pdf_template' => 'orcamento_pdf', 'quotes.whatsapp.materials_template' => 'orcamento_com_materiais']);
        URL::forceRootUrl('https://quotes.example.test');
        URL::forceScheme('https');
    }

    public function test_sending_a_quote_with_materials_returns_three_links_with_the_same_version_and_expiration(): void
    {
        $version = $this->draft();
        $response = $this->send($version)->assertOk()->assertJsonPath('data.whatsapp_queued', false);
        foreach (['approval_url', 'pdf_url', 'materials_pdf_url'] as $field) {
            $url = $response->json('data.'.$field);
            $this->assertTrue(URL::hasValidSignature(Request::create($url)));
            parse_str(parse_url($url, PHP_URL_QUERY), $parameters);
            $this->assertSame((string) $version->id, $parameters['version']);
            $this->assertSame(strtotime($response->json('data.expires_at')), (int) $parameters['expires']);
        }
        $this->assertCount(3, collect(['approval_url', 'pdf_url', 'materials_pdf_url'])
            ->map(fn (string $field): string => $response->json('data.'.$field))
            ->unique());
        $this->assertSame('sent', $version->fresh()->status);
        $this->assertNull($version->quote->fresh()->approved_version_id);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_a_quote_without_materials_preserves_the_existing_service_only_flow(): void
    {
        $this->send($this->draft(false))->assertOk()->assertJsonPath('data.materials_pdf_url', null);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_materials_can_be_omitted_explicitly_without_deleting_the_list(): void
    {
        $version = $this->draft();
        $this->send($version, ['include_materials' => false])->assertOk()->assertJsonPath('data.materials_pdf_url', null);
        $this->assertSame(1, $version->quote->materials()->count());
        Http::assertNothingSent();
    }

    #[DataProvider('invalidInclusionFlags')]
    public function test_invalid_inclusion_flags_leave_the_version_in_draft(mixed $flag): void
    {
        $version = $this->draft()->refresh();
        $attributes = $version->getAttributes();
        $this->send($version, ['include_materials' => $flag])->assertUnprocessable()->assertJsonValidationErrors('include_materials');
        $this->assertSame($attributes, $version->fresh()->getAttributes());
        Queue::assertNothingPushed();
    }

    public static function invalidInclusionFlags(): array
    {
        return [[null], ['yes'], [[]], [2]];
    }

    public function test_the_signed_materials_pdf_opens_without_login_and_does_not_record_a_decision(): void
    {
        $version = $this->draft();
        $response = $this->send($version)->assertOk();
        $version->refresh();
        $attributes = $version->getAttributes();
        $this->app['auth']->forgetGuards();
        $pdf = $this->get($response->json('data.materials_pdf_url'))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        $this->assertStringContainsString('inline', $pdf->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', $pdf->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $pdf->headers->get('Cache-Control'));
        $this->assertSame($attributes, $version->fresh()->getAttributes());
        $this->assertNull($version->quote->fresh()->approved_version_id);
        $this->assertGuest();
        $text = app(MaterialsService::class)->sharedPdf($version->quote, $version->id)->getDomPDF()->getDom()->textContent;
        $this->assertStringContainsString('Pincel largo', $text);
        $this->assertStringContainsString('2,50', $text);
    }

    public function test_unsigned_expired_and_modified_materials_links_are_rejected(): void
    {
        $version = $this->draft();
        $version->update(['status' => 'sent', 'sent_at' => now()]);
        $url = $this->link($version);
        $this->getJson('/api/v1/quotes/'.$version->quote_id.'/materials/shared-pdf?version='.$version->id)->assertForbidden();
        $this->getJson($url.'&extra=changed')->assertForbidden();
        $this->getJson(str_replace('version='.$version->id, 'version=0', $url))->assertForbidden();
        $this->travel(2)->hours();
        $this->getJson($url)->assertForbidden();
    }

    public function test_an_approval_or_service_pdf_signature_cannot_be_reused_for_materials(): void
    {
        $version = $this->draft();
        $sent = $this->send($version)->assertOk();
        foreach (['approval_url', 'pdf_url'] as $field) {
            $url = $sent->json('data.'.$field);
            $query = parse_url($url, PHP_URL_QUERY);
            $this->getJson('/api/v1/quotes/'.$version->quote_id.'/materials/shared-pdf?'.$query)->assertForbidden();
        }
    }

    public function test_drafts_foreign_versions_and_versions_without_a_sent_date_are_not_exposed(): void
    {
        $version = $this->draft();
        $this->getJson($this->link($version))->assertNotFound();
        $other = QuoteVersion::factory()->sent()->create();
        $this->getJson($this->link($version, $other->id))->assertNotFound();
        $version->update(['status' => 'sent', 'sent_at' => null]);
        $this->getJson($this->link($version))->assertNotFound();
    }

    public function test_a_signed_version_parameter_cannot_be_overridden_by_the_request_body(): void
    {
        $version = $this->draft();
        $version->update(['status' => 'sent', 'sent_at' => now()]);
        $other = QuoteVersion::factory()->sent()->create();
        $this->json('GET', $this->link($version), ['version' => $other->id])->assertOk();
    }

    #[DataProvider('publishedStatuses')]
    public function test_the_list_stays_available_after_a_service_decision(string $status): void
    {
        $version = $this->draft();
        $version->update(['status' => $status, 'sent_at' => now(), 'approved_at' => $status === 'approved' ? now() : null]);
        if ($status === 'approved') {
            $version->quote->update(['approved_version_id' => $version->id]);
        }
        $this->get($this->link($version))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public static function publishedStatuses(): array
    {
        return [['sent'], ['approved'], ['rejected']];
    }

    public function test_cancellation_revokes_the_materials_link(): void
    {
        $version = $this->draft();
        $version->update(['status' => 'sent', 'sent_at' => now()]);
        QuoteCancellation::factory()->for($version->quote)->create();
        $this->getJson($this->link($version))->assertNotFound();
    }

    public function test_the_information_only_pdf_reflects_the_current_list_and_revokes_access_when_empty(): void
    {
        $version = $this->draft();
        $version->update(['status' => 'sent', 'sent_at' => now()]);
        $material = $version->quote->materials()->firstOrFail();
        $material->update(['name' => 'Pincel atualizado', 'quantity' => '4.25']);
        $other = QuoteMaterial::factory()->create(['name' => 'Material de outro cliente']);
        $text = app(MaterialsService::class)->sharedPdf($version->quote, $version->id)->getDomPDF()->getDom()->textContent;
        $this->assertStringContainsString('Pincel atualizado', $text);
        $this->assertStringContainsString('4,25', $text);
        $this->assertStringNotContainsString($other->name, $text);
        $material->delete();
        $this->getJson($this->link($version))->assertNotFound();
    }

    public function test_materials_do_not_have_a_public_approval_endpoint(): void
    {
        $version = $this->draft();
        $version->update(['status' => 'sent', 'sent_at' => now()]);
        $this->postJson($this->link($version), ['decision' => 'approved'])->assertMethodNotAllowed();
        $this->assertSame('sent', $version->fresh()->status);
        $this->assertNull($version->quote->fresh()->approved_version_id);
    }

    public function test_combined_sending_queues_only_one_encrypted_job_with_both_pdf_links(): void
    {
        $version = $this->draft();
        $version->quote->client->update(['name' => 'Nome atualizado', 'phone' => '41988881234']);
        $this->enableSending();
        $response = $this->send($version, ['send_whatsapp' => true, 'whatsapp_opt_in' => true])
            ->assertOk()->assertJsonPath('data.whatsapp_queued', true);

        Queue::assertPushed(SendQuoteWhatsApp::class, function (SendQuoteWhatsApp $job) use ($version, $response): bool {
            return $job instanceof ShouldBeEncrypted && $job->afterCommit === true
                && $job->quoteVersionId === $version->id && $job->recipient === '5541999991234'
                && $job->clientName === 'Cliente histórico' && $job->template === 'orcamento_com_materiais'
                && $job->approvalUrl === $response->json('data.approval_url')
                && $job->pdfUrl === $response->json('data.pdf_url')
                && $job->materialsPdfUrl === $response->json('data.materials_pdf_url');
        });
        Queue::assertPushed(SendQuoteWhatsApp::class, 1);
        Http::assertNothingSent();
    }

    public function test_a_missing_combined_template_rolls_back_without_silently_omitting_materials(): void
    {
        $version = $this->draft()->refresh();
        $attributes = $version->getAttributes();
        $this->enableSending();
        config(['quotes.whatsapp.materials_template' => null]);
        $this->send($version, ['send_whatsapp' => true, 'whatsapp_opt_in' => true])
            ->assertUnprocessable()->assertJsonPath('errors.send_whatsapp.0', __('quotes.whatsapp_materials_template_required'));
        $this->assertSame($attributes, $version->fresh()->getAttributes());
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_service_only_sending_explicitly_omits_materials_and_keeps_the_four_parameter_template(): void
    {
        $version = $this->draft();
        $this->enableSending();
        config(['quotes.whatsapp.materials_template' => null]);
        $this->send($version, ['send_whatsapp' => true, 'whatsapp_opt_in' => true, 'include_materials' => false])
            ->assertOk()->assertJsonPath('data.materials_pdf_url', null);
        Queue::assertPushed(SendQuoteWhatsApp::class, fn (SendQuoteWhatsApp $job): bool => $job->template === 'orcamento_pdf' && $job->materialsPdfUrl === null);
        Queue::assertPushed(SendQuoteWhatsApp::class, 1);
        Http::assertNothingSent();
    }

    public function test_combined_sending_still_requires_explicit_whatsapp_contact_permission(): void
    {
        $version = $this->draft();
        $this->enableSending();
        $this->send($version, ['send_whatsapp' => true])->assertUnprocessable()->assertJsonValidationErrors('whatsapp_opt_in');
        $this->assertSame('draft', $version->fresh()->status);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_the_combined_job_uses_the_real_adapter_with_five_positional_parameters_and_fake_http(): void
    {
        $version = $this->draft();
        $this->enableSending();
        config(['services.whatsapp' => ['access_token' => 'fake-materials-token', 'phone_number_id' => '123456789', 'graph_version' => 'v23.0']]);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'fake-materials-message']]])]);
        $response = $this->send($version, ['send_whatsapp' => true, 'whatsapp_opt_in' => true])->assertOk();
        $job = Queue::pushed(SendQuoteWhatsApp::class)->sole();
        $job->handle(app(WhatsAppSenderContract::class));

        Http::assertSent(fn (ClientRequest $request): bool => $request['to'] === '5541999991234'
            && $request['template']['name'] === 'orcamento_com_materiais'
            && $request['template']['language']['code'] === 'pt_BR'
            && collect($request['template']['components'][0]['parameters'])->pluck('text')->all() === [
                'Cliente histórico', $version->quote->number, $response->json('data.approval_url'),
                $response->json('data.pdf_url'), $response->json('data.materials_pdf_url'),
            ]);
        Http::assertSentCount(1);
    }

    public function test_a_materials_job_without_the_service_pdf_is_rejected_before_sending(): void
    {
        $this->enableSending();
        $sender = Mockery::mock(WhatsAppSenderContract::class);
        $sender->shouldNotReceive('sendTemplate');
        $job = new SendQuoteWhatsApp('5541999991234', 'Cliente', 'QUO-TEST', 'https://quotes.example.test/approval',
            now()->addHour()->toIso8601String(), 'orcamento_com_materiais', 'pt_BR', null, null, 'https://quotes.example.test/materials');
        $this->expectException(LogicException::class);
        $job->handle($sender);
    }
}
