<?php

declare(strict_types=1);

namespace Tests\Feature\Quotes;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteItem;
use App\Modules\Quotes\Models\QuoteVersion;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShowQuoteTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Quote tests require the configured PostgreSQL connection in the testing environment.');
        }

        $this->beginConfiguredDatabaseTransaction();
    }

    public function test_a_real_token_retrieves_only_the_requested_quote_with_ordered_versions_and_items(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('show-quote');
        $quote = Quote::factory()->for(Client::factory()->for($user))->create()->refresh();
        $secondVersion = QuoteVersion::factory()->for($quote)->sent()->create(['version_number' => 2]);
        $firstVersion = QuoteVersion::factory()->for($quote)->create(['version_number' => 1, 'payment_terms' => null])->refresh();
        $lastItem = QuoteItem::factory()->for($firstVersion)->create(['position' => 2]);
        $firstItem = QuoteItem::factory()->for($firstVersion)->create(['position' => 0]);
        $tiedItem = QuoteItem::factory()->for($firstVersion)->create(['position' => 0]);
        $secondVersionItem = QuoteItem::factory()->for($secondVersion)->create();
        QuoteVersion::factory()->create();
        $snapshot = $firstVersion->client_snapshot;
        $quote->client->update(['name' => 'Nome atual diferente do snapshot']);
        $quoteAttributes = $quote->getAttributes();
        $quoteCount = Quote::query()->count();
        $versionCount = QuoteVersion::query()->count();
        $itemCount = QuoteItem::query()->count();

        $response = $this->getJson('/api/v1/quotes/'.$quote->id, ['Authorization' => 'Bearer '.$token->plainTextToken])
            ->assertOk()->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('message', 'Orçamento consultado com sucesso.')
            ->assertJsonPath('data.id', $quote->id)
            ->assertJsonPath('data.client_id', $quote->client_id)
            ->assertJsonPath('data.number', $quote->number)
            ->assertJsonPath('data.work_status', 'open')
            ->assertJsonPath('data.approved_version_id', null)
            ->assertJsonPath('data.completed_at', null)
            ->assertJsonCount(2, 'data.versions')
            ->assertJsonPath('data.versions.0.id', $firstVersion->id)
            ->assertJsonPath('data.versions.0.version_number', 1)
            ->assertJsonPath('data.versions.0.client_snapshot', $snapshot)
            ->assertJsonPath('data.versions.0.service_address', $firstVersion->service_address)
            ->assertJsonPath('data.versions.0.description', $firstVersion->description)
            ->assertJsonPath('data.versions.0.total_cents', $firstVersion->total_cents)
            ->assertJsonPath('data.versions.0.payment_terms', null)
            ->assertJsonPath('data.versions.1.id', $secondVersion->id)
            ->assertJsonPath('data.versions.1.status', 'sent')
            ->assertJsonCount(1, 'data.versions.1.items')
            ->assertJsonPath('data.versions.1.items.0.id', $secondVersionItem->id)
            ->assertJsonMissingPath('data.client')
            ->assertJsonMissingPath('data.receipts')
            ->assertJsonMissingPath('data.expenses');

        $this->assertSame([$firstItem->id, $tiedItem->id, $lastItem->id], $response->collect('data.versions.0.items')->pluck('id')->all());
        foreach ($response->json('data.versions') as $version) {
            $this->assertArrayNotHasKey('approval_token_hash', $version);
            $this->assertArrayNotHasKey('approval_token', $version);
            $this->assertSame($quote->id, $version['quote_id']);
        }
        $this->assertSame($quoteAttributes, $quote->fresh()->getAttributes());
        $this->assertSame($quoteCount, Quote::query()->count());
        $this->assertSame($versionCount, QuoteVersion::query()->count());
        $this->assertSame($itemCount, QuoteItem::query()->count());
    }

    public function test_binding_loads_the_quote_once_and_eager_loads_relations_without_n_plus_one(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();
        foreach ([1, 2, 3] as $number) {
            $version = QuoteVersion::factory()->for($quote)->create(['version_number' => $number]);
            QuoteItem::factory()->count(2)->for($version)->create();
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $this->getJson('/api/v1/quotes/'.$quote->id)->assertOk()->assertJsonCount(3, 'data.versions');
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        foreach (['quotes', 'quote_versions', 'quote_items'] as $table) {
            $selects = array_filter($queries, fn (array $entry): bool => str_starts_with($entry['query'], 'select')
                && str_contains($entry['query'], 'from "'.$table.'"'));
            $this->assertCount(1, $selects, 'Each quote table should be loaded once: '.$table);
        }
    }

    public function test_empty_relations_and_zero_padded_identifiers_are_supported(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();

        $this->getJson('/api/v1/quotes/000'.$quote->id)
            ->assertOk()->assertJsonPath('data.id', $quote->id)->assertJsonPath('data.versions', []);
    }

    public function test_a_version_without_items_returns_an_empty_items_array(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create();

        $this->getJson('/api/v1/quotes/'.$version->quote_id)
            ->assertOk()->assertJsonCount(1, 'data.versions')->assertJsonPath('data.versions.0.items', []);
    }

    public function test_an_unknown_quote_returns_a_translated_not_found_response(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $missingId = (Quote::query()->max('id') ?? 0) + 1;

        $this->getJson('/api/v1/quotes/'.$missingId)->assertNotFound()
            ->assertExactJson(['message' => 'Orçamento não encontrado.']);
    }

    #[DataProvider('invalidIdentifiers')]
    public function test_invalid_identifiers_return_json_404_without_query_errors(string $id): void
    {
        Sanctum::actingAs(User::factory()->create());
        $response = $this->getJson('/api/v1/quotes/'.$id)->assertNotFound()
            ->assertHeader('Content-Type', 'application/json')->assertJsonMissingPath('data');

        if (ctype_digit($id)) {
            $response->assertExactJson(['message' => 'Orçamento não encontrado.']);
        }
    }

    /** @return array<string, array{string}> */
    public static function invalidIdentifiers(): array
    {
        return [
            'zero' => ['0'],
            'all zeros' => ['000'],
            'negative' => ['-1'],
            'text' => ['invalid'],
            'decimal' => ['1.5'],
            'above bigint' => ['9223372036854775808'],
            'padded above bigint' => ['0009223372036854775808'],
            '100 digits' => [str_repeat('9', 100)],
        ];
    }

    #[DataProvider('unauthenticatedTokens')]
    public function test_missing_or_invalid_tokens_cannot_read_quote_details(?string $token): void
    {
        $quote = Quote::factory()->create();
        $headers = $token === null ? [] : ['Authorization' => 'Bearer '.$token];

        $this->getJson('/api/v1/quotes/'.$quote->id, $headers)->assertUnauthorized()->assertJsonMissingPath('data');
    }

    /** @return array<string, array{string|null}> */
    public static function unauthenticatedTokens(): array
    {
        return ['missing' => [null], 'invalid' => ['invalid-show-quote-token']];
    }
}
