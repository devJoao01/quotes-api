<?php

declare(strict_types=1);

namespace Tests\Feature\Quotes;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Materials\Models\QuoteMaterial;
use App\Modules\Materials\Services\MaterialsService;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteCancellation;
use App\Modules\Quotes\Models\QuoteItem;
use App\Modules\Quotes\Models\QuoteVersion;
use App\Modules\Quotes\Services\QuoteService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class DownloadQuotePdfTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function test_real_token_downloads_the_separate_materials_pdf_without_changing_records(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('materials-pdf');
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create()->refresh();
        $quote = $version->quote->refresh();
        $material = QuoteMaterial::factory()->for($quote)->create()->refresh();
        $quoteAttributes = $quote->getAttributes();
        $versionAttributes = $version->getAttributes();
        $materialAttributes = $material->getAttributes();

        $response = $this->get('/api/v1/quotes/'.$quote->id.'/materials/pdf', [
            'Authorization' => 'Bearer '.$token->plainTextToken, 'Accept' => 'application/json',
        ])->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('materiais-orcamento-'.$quote->id.'.pdf');

        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString('%%EOF', $response->getContent());
        $this->assertSame($quoteAttributes, $quote->fresh()->getAttributes());
        $this->assertSame($versionAttributes, $version->fresh()->getAttributes());
        $this->assertSame($materialAttributes, $material->fresh()->getAttributes());
    }

    public function test_materials_pdf_only_contains_the_quotes_materials_and_escapes_their_content(): void
    {
        $quote = Quote::factory()->create();
        QuoteMaterial::factory()->for($quote)->create(['name' => 'Primeiro material <script>material</script>', 'quantity' => '2.50']);
        QuoteMaterial::factory()->for($quote)->create(['name' => 'Segundo material', 'quantity' => '1.00']);
        QuoteMaterial::factory()->create(['name' => 'Material de outro orçamento']);

        $document = $this->app->make(MaterialsService::class)->pdfForQuote($quote)->getDomPDF()->getDom();
        $text = $document->textContent;

        $this->assertStringContainsString($quote->number, $text);
        $this->assertStringContainsString('Primeiro material', $text);
        $this->assertStringContainsString('Segundo material', $text);
        $this->assertStringContainsString('<script>material</script>', $text);
        $this->assertStringContainsString('Quantidade', $text);
        $this->assertStringContainsString('2,50', $text);
        $this->assertStringContainsString('1,00', $text);
        $this->assertStringNotContainsString('Material de outro orçamento', $text);
        $this->assertSame(0, $document->getElementsByTagName('script')->length);
        $this->assertLessThan(strpos($text, 'Segundo material'), strpos($text, 'Primeiro material'));
    }

    public function test_materials_pdf_supports_an_empty_optional_list_without_a_quote_version(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();

        $this->getJson('/api/v1/quotes/'.$quote->id.'/materials/pdf')
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $text = $this->app->make(MaterialsService::class)->pdfForQuote($quote)->getDomPDF()->getDom()->textContent;
        $this->assertStringContainsString('Nenhum material informado.', $text);
        $this->assertSame(0, $quote->materials()->count());
    }

    public function test_materials_pdf_requires_authentication(): void
    {
        $quote = Quote::factory()->create();

        foreach ([[], ['Authorization' => 'Bearer invalid-materials-token']] as $headers) {
            $this->getJson('/api/v1/quotes/'.$quote->id.'/materials/pdf', $headers)->assertUnauthorized();
        }
    }

    public function test_materials_pdf_missing_and_overflow_identifiers_return_not_found(): void
    {
        Sanctum::actingAs(User::factory()->create());

        foreach ([(Quote::query()->max('id') ?? 0) + 1, '9223372036854775808'] as $id) {
            $this->getJson('/api/v1/quotes/'.$id.'/materials/pdf')->assertNotFound()
                ->assertExactJson(['message' => __('quotes.not_found')]);
        }
    }

    public function test_send_returns_a_public_pdf_link_that_opens_without_authentication(): void
    {
        $user = User::factory()->create();
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create();
        $token = $user->createToken('shared-pdf');
        $response = $this->postJson('/api/v1/quotes/'.$version->quote_id.'/send', [], [
            'Authorization' => 'Bearer '.$token->plainTextToken,
        ])->assertOk();

        $this->app['auth']->forgetGuards();
        $this->get($response->json('data.pdf_url'))->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertGuest();
        parse_str(parse_url($response->json('data.pdf_url'), PHP_URL_QUERY), $parameters);
        $this->assertSame((string) $version->id, $parameters['version']);
        $this->assertSame(strtotime($response->json('data.expires_at')), (int) $parameters['expires']);
    }

    public function test_public_pdf_requires_an_unmodified_unexpired_signature(): void
    {
        $version = QuoteVersion::factory()->sent()->create();
        $parameters = ['quote' => $version->quote_id, 'version' => $version->id];
        $valid = URL::temporarySignedRoute('quotes.shared-pdf', now()->addHour(), $parameters);
        $expired = URL::temporarySignedRoute('quotes.shared-pdf', now()->subMinute(), $parameters);

        $this->getJson($expired)->assertForbidden();
        $this->getJson($valid.'&extra=changed')->assertForbidden();
        $this->getJson('/api/v1/quotes/'.$version->quote_id.'/shared-pdf?version='.$version->id)->assertForbidden();
        $response = $this->get($valid)->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('inline', $response->headers->get('Content-Disposition'));
    }

    public function test_public_pdf_uses_the_published_snapshot_not_a_newer_draft(): void
    {
        $version = QuoteVersion::factory()->sent()->create(['description' => 'Conteúdo enviado'])->refresh();
        QuoteVersion::factory()->for($version->quote)->create(['version_number' => 2, 'description' => 'Rascunho novo']);
        $attributes = $version->getAttributes();
        $text = $this->app->make(QuoteService::class)->sharedPdf($version->quote, $version->id)->getDomPDF()->getDom()->textContent;

        $this->assertStringContainsString('Conteúdo enviado', $text);
        $this->assertStringNotContainsString('Rascunho novo', $text);
        $this->assertSame($attributes, $version->fresh()->getAttributes());
    }

    public function test_signed_pdf_cannot_expose_drafts_or_versions_of_another_quote(): void
    {
        $draft = QuoteVersion::factory()->create();
        $other = QuoteVersion::factory()->sent()->create();
        foreach ([$draft->id, $other->id] as $versionId) {
            $url = URL::temporarySignedRoute('quotes.shared-pdf', now()->addHour(), [
                'quote' => $draft->quote_id, 'version' => $versionId,
            ]);
            $this->getJson($url)->assertNotFound();
        }
    }

    public function test_public_pdf_remains_available_after_a_decision_but_requires_a_sent_date(): void
    {
        $version = QuoteVersion::factory()->sent()->create();
        $url = URL::temporarySignedRoute('quotes.shared-pdf', now()->addHour(), [
            'quote' => $version->quote_id, 'version' => $version->id,
        ]);

        foreach (['approved', 'rejected'] as $status) {
            $version->update(['status' => $status]);
            $this->get($url)->assertOk();
        }

        $version->update(['sent_at' => null]);
        $this->getJson($url)->assertNotFound();
    }

    public function test_cancellation_revokes_access_even_with_a_valid_pdf_signature(): void
    {
        $version = QuoteVersion::factory()->sent()->create();
        $url = URL::temporarySignedRoute('quotes.shared-pdf', now()->addHour(), [
            'quote' => $version->quote_id, 'version' => $version->id,
        ]);
        QuoteCancellation::factory()->for($version->quote)->create();

        $this->getJson($url)->assertNotFound();
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Quote tests require PostgreSQL in the testing environment.');
        }

        $this->beginConfiguredDatabaseTransaction();
    }

    public function test_real_token_downloads_a_pdf_without_changing_the_quote(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('quote-pdf');
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create()->refresh();
        QuoteItem::factory()->for($version)->create();
        $quote = $version->quote->refresh();
        $quoteAttributes = $quote->getAttributes();
        $versionAttributes = $version->getAttributes();

        $response = $this->get('/api/v1/quotes/'.$quote->id.'/pdf', [
            'Authorization' => 'Bearer '.$token->plainTextToken, 'Accept' => 'application/json',
        ])->assertOk()->assertHeader('Content-Type', 'application/pdf')
            ->assertDownload('orcamento-'.$quote->id.'.pdf');

        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString('%%EOF', $response->getContent());
        $this->assertSame($quoteAttributes, $quote->fresh()->getAttributes());
        $this->assertSame($versionAttributes, $version->fresh()->getAttributes());
    }

    public function test_latest_version_uses_snapshot_escapes_content_and_orders_its_own_items(): void
    {
        $quote = Quote::factory()->create();
        $latest = QuoteVersion::factory()->for($quote)->create([
            'version_number' => 2, 'description' => '<script>untrusted</script>',
            'client_snapshot' => ['name' => 'Cliente histórico'], 'total_cents' => 12345,
            'payment_terms' => null,
        ]);
        QuoteVersion::factory()->for($quote)->create(['version_number' => 1, 'description' => 'Descrição antiga']);
        QuoteItem::factory()->for($latest)->create(['position' => 2, 'description' => 'Último item']);
        QuoteItem::factory()->for($latest)->create(['position' => 0, 'description' => 'Primeiro item']);
        $quote->client->update(['name' => 'Cadastro atual']);

        $html = $this->app->make(QuoteService::class)->pdf($quote)->getDomPDF()->getDom();
        $text = $html->textContent;
        $this->assertStringContainsString('Versão 2', $text);
        $this->assertStringContainsString('Cliente histórico', $text);
        $this->assertStringNotContainsString('Cadastro atual', $text);
        $this->assertStringNotContainsString('Descrição antiga', $text);
        $this->assertStringContainsString('R$ 123,45', $text);
        $this->assertStringContainsString('Não informadas', $text);
        $this->assertStringContainsString('<script>untrusted</script>', $text);
        $this->assertSame(0, $html->getElementsByTagName('script')->length);
        $this->assertLessThan(strpos($text, 'Último item'), strpos($text, 'Primeiro item'));
    }

    public function test_zero_total_and_no_items_generate_a_pdf(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create(['total_cents' => 0, 'payment_terms' => null]);
        $this->getJson('/api/v1/quotes/'.$version->quote_id.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_missing_version_returns_a_translated_validation_error(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();
        $this->getJson('/api/v1/quotes/'.$quote->id.'/pdf')->assertUnprocessable()
            ->assertJsonValidationErrors('quote')->assertJsonPath('errors.quote.0', __('quotes.no_version_for_pdf'));
    }

    public function test_missing_and_overflow_identifiers_return_not_found(): void
    {
        Sanctum::actingAs(User::factory()->create());
        foreach ([(Quote::query()->max('id') ?? 0) + 1, '9223372036854775808'] as $id) {
            $this->getJson('/api/v1/quotes/'.$id.'/pdf')->assertNotFound()
                ->assertExactJson(['message' => __('quotes.not_found')]);
        }
    }

    public function test_missing_and_invalid_tokens_cannot_download_the_pdf(): void
    {
        $version = QuoteVersion::factory()->create();
        foreach ([[], ['Authorization' => 'Bearer invalid-pdf-token']] as $headers) {
            $this->getJson('/api/v1/quotes/'.$version->quote_id.'/pdf', $headers)->assertUnauthorized();
        }
    }
}
