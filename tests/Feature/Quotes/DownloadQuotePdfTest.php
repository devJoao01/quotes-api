<?php

declare(strict_types=1);

namespace Tests\Feature\Quotes;

use App\Models\User;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteItem;
use App\Modules\Quotes\Models\QuoteVersion;
use App\Modules\Quotes\Services\QuoteService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class DownloadQuotePdfTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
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
        $token = User::factory()->create()->createToken('quote-pdf');
        $version = QuoteVersion::factory()->create()->refresh();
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
        Sanctum::actingAs(User::factory()->create());
        $version = QuoteVersion::factory()->create(['total_cents' => 0, 'payment_terms' => null]);
        $this->getJson('/api/v1/quotes/'.$version->quote_id.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_missing_version_returns_a_translated_validation_error(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $quote = Quote::factory()->create();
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
