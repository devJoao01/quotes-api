<?php

declare(strict_types=1);

namespace Tests\Feature\Quotes;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Laravel\Scout\Engines\DatabaseEngine;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IndexQuoteTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing')
            || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Quote tests require the configured PostgreSQL connection in the testing environment.');
        }

        $this->beginConfiguredDatabaseTransaction();
    }

    public function test_a_real_token_lists_paginated_summaries_without_versions(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('list-quotes');
        Quote::factory()->for(Client::factory()->for($user))->count(16)->create();
        $quoteCount = Quote::query()->count();
        $expectedIds = Quote::query()->whereHas('client', fn (Builder $query): Builder => $query->where('user_id', $user->id))->orderByDesc('created_at')->orderByDesc('id')->pluck('id')->all();

        $response = $this->getJson('/api/v1/quotes', ['Authorization' => 'Bearer '.$token->plainTextToken])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonCount(15, 'data')
            ->assertJsonPath('meta.total', count($expectedIds))
            ->assertJsonPath('meta.per_page', 15)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonPath('message', 'Orçamentos consultados com sucesso.')
            ->assertJsonStructure(['links' => ['first', 'last', 'prev', 'next'], 'meta']);

        $this->assertSame(array_slice($expectedIds, 0, 15), $response->collect('data')->pluck('id')->all());
        foreach ($response->json('data') as $summary) {
            $this->assertArrayNotHasKey('versions', $summary);
            $this->assertArrayHasKey('client_id', $summary);
            $this->assertArrayHasKey('number', $summary);
        }
        $this->assertSame($quoteCount, Quote::query()->count());
    }

    public function test_search_uses_the_database_engine_and_only_the_number_column(): void
    {
        $quote = Quote::factory()->make();
        $this->assertSame('database', config('scout.driver'));
        $this->assertInstanceOf(DatabaseEngine::class, $quote->searchableUsing());
        $this->assertSame(['number' => $quote->number], $quote->toSearchableArray());
        $this->assertSame(['number'], array_keys((new Quote)->toSearchableArray()));
    }

    public function test_partial_case_insensitive_search_paginates_matches_in_creation_and_id_order(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $term = 'Scout'.str_replace('-', '', (string) Str::uuid());
        $timestamp = now()->startOfSecond();
        $firstAtSameTime = Quote::factory()->for(Client::factory()->for($user))->create(['number' => 'QUO-'.$term.'-a', 'created_at' => $timestamp]);
        $secondAtSameTime = Quote::factory()->for(Client::factory()->for($user))->create(['number' => 'QUO-'.$term.'-b', 'created_at' => $timestamp]);
        $older = Quote::factory()->for(Client::factory()->for($user))->create(['number' => 'QUO-'.$term.'-old', 'created_at' => $timestamp->copy()->subDay()]);
        Quote::factory()->for(Client::factory()->for($user))->create(['number' => 'Unrelated-'.Str::uuid(), 'created_at' => $timestamp->copy()->addDay()]);

        $parameters = ['query' => strtolower($term), 'per_page' => 2, 'ignored' => 'not-in-links'];
        $response = $this->getJson('/api/v1/quotes?'.http_build_query($parameters))
            ->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2);
        $this->assertSame([$secondAtSameTime->id, $firstAtSameTime->id], $response->collect('data')->pluck('id')->all());

        foreach (['first', 'last', 'next'] as $key) {
            parse_str(parse_url($response->json('links.'.$key), PHP_URL_QUERY), $linkParameters);
            $this->assertSame(strtolower($term), $linkParameters['query']);
            $this->assertSame('2', $linkParameters['per_page']);
            $this->assertArrayNotHasKey('ignored', $linkParameters);
        }
        parse_str(parse_url($response->json('links.next'), PHP_URL_QUERY), $nextParameters);
        $next = $this->getJson('/api/v1/quotes?'.http_build_query($nextParameters))
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $older->id)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('links.next', null);
        parse_str(parse_url($next->json('links.prev'), PHP_URL_QUERY), $previousParameters);
        $this->assertSame(strtolower($term), $previousParameters['query']);
        $this->assertSame('1', $previousParameters['page']);
    }

    public function test_a_missing_term_returns_an_empty_paginated_result(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        Quote::factory()->for(Client::factory()->for($user))->create();

        $this->getJson('/api/v1/quotes?'.http_build_query(['query' => (string) Str::uuid()]))
            ->assertOk()->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('links.prev', null)
            ->assertJsonPath('links.next', null);
    }

    public function test_an_empty_query_keeps_unfiltered_results_and_clean_pagination_links(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        Quote::factory()->for(Client::factory()->for($user))->count(2)->create();
        $expectedIds = Quote::query()->whereHas('client', fn (Builder $query): Builder => $query->where('user_id', $user->id))->orderByDesc('created_at')->orderByDesc('id')->pluck('id')->all();

        $response = $this->getJson('/api/v1/quotes?query=&per_page=1&ignored=value')
            ->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $expectedIds[0])
            ->assertJsonPath('meta.total', count($expectedIds));

        foreach (['first', 'last', 'next'] as $key) {
            parse_str(parse_url($response->json('links.'.$key), PHP_URL_QUERY), $parameters);
            $this->assertArrayNotHasKey('query', $parameters);
            $this->assertArrayNotHasKey('ignored', $parameters);
            $this->assertSame('1', $parameters['per_page']);
        }
    }

    public function test_zero_is_not_treated_as_an_empty_search(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $match = Quote::factory()->for(Client::factory()->for($user))->create(['number' => 'QUO-ZERO-0-'.Str::uuid()]);
        $unmatched = Quote::factory()->for(Client::factory()->for($user))->create(['number' => 'QUO-NONE-'.str_replace('0', 'Z', (string) Str::uuid())]);
        $expectedIds = Quote::query()->whereHas('client', fn (Builder $query): Builder => $query->where('user_id', $user->id))->where('number', 'ilike', '%0%')
            ->orderByDesc('created_at')->orderByDesc('id')->pluck('id')->all();

        $response = $this->getJson('/api/v1/quotes?query=0&per_page=100')
            ->assertOk()->assertJsonPath('meta.total', count($expectedIds));
        $this->assertSame(array_slice($expectedIds, 0, 100), $response->collect('data')->pluck('id')->all());
        $this->assertContains($match->id, $expectedIds);
        $this->assertNotContains($unmatched->id, $expectedIds);
    }

    public function test_maximum_query_length_and_page_size_are_accepted(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $term = str_pad((string) Str::uuid(), 255, 'x');

        $this->getJson('/api/v1/quotes?'.http_build_query(['query' => $term, 'per_page' => 100]))
            ->assertOk()->assertJsonPath('meta.per_page', 100)->assertJsonPath('meta.total', 0);
    }

    public function test_a_page_beyond_the_last_preserves_the_filtered_total(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $quote = Quote::factory()->for(Client::factory()->for($user))->create(['number' => 'QUO-'.Str::uuid()]);

        $this->getJson('/api/v1/quotes?'.http_build_query(['query' => $quote->number, 'page' => 2147483647]))
            ->assertOk()->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.current_page', 2147483647)
            ->assertJsonPath('links.next', null);
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_return_translated_validation_errors(string $query, string $field, string $message): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/quotes?'.$query)
            ->assertUnprocessable()->assertJsonValidationErrors([$field])
            ->assertJsonPath('errors.'.$field.'.0', $message);
    }

    /** @return array<string, array{string, string, string}> */
    public static function invalidFilters(): array
    {
        return [
            'long query' => ['query='.str_repeat('x', 256), 'query', 'O campo busca não pode ser superior a 255 caracteres.'],
            'array query' => ['query[]=text', 'query', 'O campo busca deve ser uma string.'],
            'zero page size' => ['per_page=0', 'per_page', 'O campo itens por página deve ser pelo menos 1.'],
            'oversized page' => ['per_page=101', 'per_page', 'O campo itens por página não pode ser superior a 100.'],
            'text page size' => ['per_page=text', 'per_page', 'O campo itens por página deve ser um número inteiro.'],
            'array page size' => ['per_page[]=1', 'per_page', 'O campo itens por página deve ser um número inteiro.'],
            'zero page' => ['page=0', 'page', 'O campo página deve ser pelo menos 1.'],
            'negative page' => ['page=-1', 'page', 'O campo página deve ser pelo menos 1.'],
            'decimal page' => ['page=1.5', 'page', 'O campo página deve ser um número inteiro.'],
            'array page' => ['page[]=1', 'page', 'O campo página deve ser um número inteiro.'],
            'overflow page' => ['page=2147483648', 'page', 'O campo página não pode ser superior a 2147483647.'],
        ];
    }

    #[DataProvider('unauthenticatedTokens')]
    public function test_missing_or_invalid_authentication_does_not_expose_quotes(?string $token): void
    {
        $headers = $token === null ? [] : ['Authorization' => 'Bearer '.$token];
        $this->getJson('/api/v1/quotes', $headers)
            ->assertUnauthorized()->assertJsonMissingPath('data');
    }

    /** @return array<string, array{string|null}> */
    public static function unauthenticatedTokens(): array
    {
        return ['missing' => [null], 'invalid' => ['invalid-quote-token']];
    }
}
