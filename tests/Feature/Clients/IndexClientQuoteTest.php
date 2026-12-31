<?php

declare(strict_types=1);

namespace Tests\Feature\Clients;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IndexClientQuoteTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing')
            || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Client tests require the configured PostgreSQL connection in the testing environment.');
        }

        $this->beginConfiguredDatabaseTransaction();
    }

    public function test_a_real_token_can_list_only_the_requested_clients_quotes(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('list-client-quotes');
        $client = Client::factory()->for($user)->create();
        $quote = Quote::factory()->for($client)->completed()->create()->refresh();
        $other = Quote::factory()->create();
        $attributes = $quote->getAttributes();
        $count = Quote::query()->count();

        $this->getJson('/api/v1/clients/'.$client->id.'/quotes', [
            'Authorization' => 'Bearer '.$token->plainTextToken,
        ])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0', [
                'id' => $quote->id,
                'client_id' => $client->id,
                'number' => $quote->number,
                'work_status' => 'completed',
                'completed_at' => $quote->completed_at->toIso8601String(),
                'created_at' => $quote->created_at->toIso8601String(),
                'updated_at' => $quote->updated_at->toIso8601String(),
            ])
            ->assertJsonPath('message', 'Orçamentos do cliente consultados com sucesso.')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.per_page', 15)
            ->assertJsonStructure(['links' => ['first', 'last', 'prev', 'next'], 'meta'])
            ->assertJsonMissing(['id' => $other->id])
            ->assertJsonMissingPath('data.0.versions')
            ->assertJsonMissingPath('data.0.receipts');

        $this->assertSame($count, Quote::query()->count());
        $this->assertSame($attributes, $quote->fresh()->getAttributes());
    }

    public function test_a_client_without_quotes_returns_an_empty_paginated_list(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create();
        Quote::factory()->create();

        $this->getJson('/api/v1/clients/'.$client->id.'/quotes')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('links.next', null);
    }

    public function test_quotes_are_ordered_by_creation_date_then_id_and_pagination_keeps_only_validated_parameters(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create();
        $older = Quote::factory()->for($client)->create(['created_at' => now()->subDay()]);
        $createdAt = now()->startOfSecond();
        $second = Quote::factory()->for($client)->create(['created_at' => $createdAt]);
        $first = Quote::factory()->for($client)->create(['created_at' => $createdAt]);
        Quote::factory()->create(['created_at' => now()->addDay()]);
        $path = '/api/v1/clients/'.$client->id.'/quotes';

        $response = $this->getJson($path.'?per_page=2&ignored=value')
            ->assertOk()
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.1.id', $second->id)
            ->assertJsonPath('data.0.completed_at', null)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2);

        parse_str(parse_url($response->json('links.next'), PHP_URL_QUERY), $query);
        $this->assertSame(['per_page' => '2', 'page' => '2'], $query);
        $this->assertSame($path, parse_url($response->json('links.next'), PHP_URL_PATH));

        $this->getJson($path.'?'.http_build_query($query))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $older->id)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('links.next', null);
    }

    public function test_default_pagination_returns_fifteen_quotes_and_an_out_of_range_page_is_empty(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create();
        Quote::factory()->count(16)->for($client)->create();
        $path = '/api/v1/clients/'.$client->id.'/quotes';

        $this->getJson($path)->assertOk()->assertJsonCount(15, 'data')->assertJsonPath('meta.total', 16);
        $this->getJson($path.'?page=3')->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total', 16);
        $this->getJson($path.'?per_page=100')->assertOk()->assertJsonCount(16, 'data');
    }

    #[DataProvider('invalidPagination')]
    public function test_invalid_pagination_returns_validation_errors(string $query, string $field): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create();

        $this->getJson('/api/v1/clients/'.$client->id.'/quotes?'.$query)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);
    }

    /** @return array<string, array{string, string}> */
    public static function invalidPagination(): array
    {
        return [
            'zero size' => ['per_page=0', 'per_page'],
            'large size' => ['per_page=101', 'per_page'],
            'text size' => ['per_page=abc', 'per_page'],
            'array size' => ['per_page[]=10', 'per_page'],
            'zero page' => ['page=0', 'page'],
            'large page' => ['page=2147483648', 'page'],
            'decimal page' => ['page=1.5', 'page'],
        ];
    }

    public function test_an_unknown_client_returns_the_localized_404_even_with_invalid_pagination(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $id = ((int) Client::query()->max('id')) + 1;

        $this->getJson('/api/v1/clients/'.$id.'/quotes?per_page=0')
            ->assertNotFound()
            ->assertExactJson(['message' => 'Cliente não encontrado.']);
    }

    public function test_anonymous_requests_cannot_list_quotes_or_probe_client_existence(): void
    {
        $client = Client::factory()->create();
        Quote::factory()->for($client)->create();
        $missingId = ((int) Client::query()->max('id')) + 1;

        foreach ([$client->id, $missingId] as $id) {
            $this->getJson('/api/v1/clients/'.$id.'/quotes')
                ->assertUnauthorized()
                ->assertJsonMissingPath('data');
        }
    }

    public function test_responses_are_json_without_a_json_accept_header_and_zero_padded_ids_resolve(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create();
        $quote = Quote::factory()->for($client)->create();

        $this->get('/api/v1/clients/0'.$client->id.'/quotes', ['Accept' => 'text/html'])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('data.0.id', $quote->id);
    }
}
