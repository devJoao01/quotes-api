<?php

declare(strict_types=1);

namespace Tests\Feature\Clients;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Laravel\Scout\Engines\DatabaseEngine;
use Laravel\Scout\Searchable;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class IndexClientTest extends TestCase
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

    public function test_a_real_token_can_list_clients_with_resource_fields_and_pagination(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('list-clients');
        $client = Client::factory()->for($user)->create([
            'document' => null, 'email' => null, 'phone' => null, 'address' => null,
        ])->refresh();
        $orderedIds = Client::query()->where('user_id', $user->id)->orderBy('name')->orderBy('id')->pluck('id')->all();
        $index = array_search($client->id, $orderedIds, true);
        $page = intdiv($index, 15) + 1;
        $attributes = $client->getAttributes();
        $clientCount = Client::query()->count();

        $this->getJson('/api/v1/clients?page='.$page, ['Authorization' => 'Bearer '.$token->plainTextToken])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonCount(min(15, count($orderedIds) - ($page - 1) * 15), 'data')
            ->assertJsonPath('data.'.($index % 15), [
                'id' => $client->id,
                'name' => $client->name,
                'document' => null,
                'email' => null,
                'phone' => null,
                'address' => null,
                'created_at' => $client->created_at->toIso8601String(),
                'updated_at' => $client->updated_at->toIso8601String(),
            ])
            ->assertJsonPath('message', 'Clientes consultados com sucesso.')
            ->assertJsonPath('meta.total', count($orderedIds))
            ->assertJsonPath('meta.per_page', 15)
            ->assertJsonPath('meta.current_page', $page)
            ->assertJsonStructure(['links' => ['first', 'last', 'prev', 'next'], 'meta']);

        $this->assertSame($clientCount, Client::query()->count());
        $this->assertSame($attributes, $client->fresh()->getAttributes());
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->accessToken->id]);
    }

    public function test_listing_returns_fifteen_clients_per_page(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $clientCount = Client::query()->where('user_id', $user->id)->count();
        Client::factory()->for($user)->count(16)->create();

        $this->getJson('/api/v1/clients')
            ->assertOk()
            ->assertJsonCount(15, 'data')
            ->assertJsonPath('meta.total', $clientCount + 16)
            ->assertJsonPath('meta.per_page', 15)
            ->assertJsonPath('meta.current_page', 1);
    }

    public function test_clients_are_ordered_by_name_and_id_and_page_links_keep_only_pagination(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $name = 'Cliente '.Str::uuid();
        $first = Client::factory()->for($user)->create(['name' => $name]);
        $second = Client::factory()->for($user)->create(['name' => $name]);
        Client::factory()->for($user)->create();
        $expectedIds = Client::query()->where('user_id', $user->id)->orderBy('name')->orderBy('id')->pluck('id')->all();
        $this->assertLessThan(array_search($second->id, $expectedIds, true), array_search($first->id, $expectedIds, true));

        $response = $this->getJson('/api/v1/clients?per_page=2&ignored=not-in-links')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', count($expectedIds))
            ->assertJsonPath('meta.last_page', (int) ceil(count($expectedIds) / 2));
        $this->assertSame(array_slice($expectedIds, 0, 2), $response->collect('data')->pluck('id')->all());

        parse_str(parse_url($response->json('links.next'), PHP_URL_QUERY), $nextPageQuery);
        $this->assertSame(['per_page' => '2', 'page' => '2'], $nextPageQuery);
        $next = $this->getJson('/api/v1/clients?'.http_build_query($nextPageQuery))
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2);
        $this->assertSame(array_slice($expectedIds, 2, 2), $next->collect('data')->pluck('id')->all());
    }

    public function test_a_page_beyond_the_last_returns_no_clients_but_preserves_the_total(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        Client::factory()->for($user)->create();
        $clientCount = Client::query()->where('user_id', $user->id)->count();

        $this->getJson('/api/v1/clients?page=2147483647')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', $clientCount)
            ->assertJsonPath('meta.current_page', 2147483647)
            ->assertJsonPath('links.next', null);
    }

    public function test_the_maximum_page_size_is_accepted(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/v1/clients?per_page=100')
            ->assertOk()->assertJsonPath('meta.per_page', 100);
    }

    #[DataProvider('searchableTextFields')]
    public function test_search_matches_partial_text_case_insensitively(string $field): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $term = 'Scout'.str_replace('-', '', (string) Str::uuid());
        $client = Client::factory()->for($user)->create([
            $field => $field === 'email' ? 'before'.$term.'after@example.test' : 'Before '.$term.' After',
        ]);
        Client::factory()->for($user)->create();

        $this->getJson('/api/v1/clients?'.http_build_query(['query' => strtolower($term)]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $client->id)
            ->assertJsonPath('meta.total', 1);
    }

    /** @return array<string, array{string}> */
    public static function searchableTextFields(): array
    {
        return ['name' => ['name'], 'email' => ['email']];
    }

    public function test_clients_use_scout_with_the_database_engine_and_explicit_searchable_fields(): void
    {
        $client = Client::factory()->make();

        $this->assertSame('database', config('scout.driver'));
        $this->assertContains(Searchable::class, class_uses_recursive(Client::class));
        $this->assertInstanceOf(DatabaseEngine::class, $client->searchableUsing());
        $this->assertEqualsCanonicalizing(['name', 'email', 'document'], array_keys($client->toSearchableArray()));
        $this->assertSame([
            'name' => $client->name,
            'email' => $client->email,
            'document' => $client->document,
        ], $client->toSearchableArray());
        $this->assertEqualsCanonicalizing(['name', 'email', 'document'], array_keys((new Client)->toSearchableArray()));
    }

    public function test_search_matches_a_partial_unmasked_document(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $document = fake('pt_BR')->unique()->cpf(false);
        $term = substr($document, 1, 9);
        while (Client::query()->where('user_id', $user->id)->where(function (Builder $query) use ($term): void {
            $query->where('name', 'ilike', '%'.$term.'%')
                ->orWhere('email', 'ilike', '%'.$term.'%')
                ->orWhere('document', 'ilike', '%'.$term.'%');
        })->exists()) {
            $document = fake('pt_BR')->unique()->cpf(false);
            $term = substr($document, 1, 9);
        }
        $client = Client::factory()->for($user)->create(['document' => $document]);

        $this->getJson('/api/v1/clients?'.http_build_query(['query' => $term]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $client->id)
            ->assertJsonPath('data.0.document', $document)
            ->assertJsonPath('meta.total', 1);
    }

    public function test_search_returns_no_results_and_does_not_search_address(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $term = 'Scout'.str_replace('-', '', (string) Str::uuid());
        Client::factory()->for($user)->create(['address' => $term]);

        $this->getJson('/api/v1/clients?'.http_build_query(['query' => $term]))
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('links.next', null);
    }

    public function test_search_paginates_only_matches_in_name_and_id_order_and_preserves_query_links(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $term = 'Scout'.str_replace('-', '', (string) Str::uuid());
        $last = Client::factory()->for($user)->create(['name' => 'Zulu '.$term]);
        $first = Client::factory()->for($user)->create(['name' => 'Alpha '.$term]);
        $second = Client::factory()->for($user)->create(['name' => $first->name]);
        Client::factory()->for($user)->create(['name' => 'Aardvark unrelated']);

        $response = $this->getJson('/api/v1/clients?'.http_build_query([
            'query' => $term, 'per_page' => 2, 'ignored' => 'not-in-links',
        ]))->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2);
        $this->assertSame([$first->id, $second->id], $response->collect('data')->pluck('id')->all());

        foreach (['first', 'last', 'next'] as $link) {
            parse_str(parse_url($response->json('links.'.$link), PHP_URL_QUERY), $parameters);
            $this->assertSame($term, $parameters['query']);
            $this->assertSame('2', $parameters['per_page']);
            $this->assertArrayNotHasKey('ignored', $parameters);
        }

        parse_str(parse_url($response->json('links.next'), PHP_URL_QUERY), $nextParameters);
        $next = $this->getJson('/api/v1/clients?'.http_build_query($nextParameters))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $last->id)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('links.next', null);
        parse_str(parse_url($next->json('links.prev'), PHP_URL_QUERY), $previousParameters);
        $this->assertSame($term, $previousParameters['query']);
        $this->assertSame('1', $previousParameters['page']);
    }

    public function test_an_empty_query_lists_all_clients(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        Client::factory()->for($user)->create();
        $expectedIds = Client::query()->where('user_id', $user->id)->orderBy('name')->orderBy('id')->pluck('id')->all();

        $response = $this->getJson('/api/v1/clients?query=')
            ->assertOk()
            ->assertJsonPath('meta.total', count($expectedIds));

        $this->assertSame(array_slice($expectedIds, 0, 15), $response->collect('data')->pluck('id')->all());

        foreach (['first', 'last', 'prev', 'next'] as $link) {
            $url = $response->json('links.'.$link);
            if ($url !== null) {
                parse_str(parse_url($url, PHP_URL_QUERY), $parameters);
                $this->assertArrayNotHasKey('query', $parameters);
            }
        }
    }

    public function test_zero_is_a_search_term_instead_of_an_empty_query(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        Client::factory()->for($user)->create(['name' => 'Zero 0 '.Str::uuid()]);
        Client::factory()->for($user)->create([
            'name' => 'Unmatched client', 'email' => null, 'document' => null,
        ]);
        $expectedIds = Client::query()->where('user_id', $user->id)->where(function (Builder $query): void {
            $query->where('name', 'ilike', '%0%')
                ->orWhere('email', 'ilike', '%0%')
                ->orWhere('document', 'ilike', '%0%');
        })->orderBy('name')->orderBy('id')->pluck('id')->all();

        $response = $this->getJson('/api/v1/clients?query=0')
            ->assertOk()
            ->assertJsonPath('meta.total', count($expectedIds));

        $this->assertSame(array_slice($expectedIds, 0, 15), $response->collect('data')->pluck('id')->all());
    }

    public function test_a_query_of_255_characters_is_accepted(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $term = str_pad(str_replace('-', '', (string) Str::uuid()), 255, 'x');

        $this->getJson('/api/v1/clients?'.http_build_query(['query' => $term]))
            ->assertOk()->assertJsonPath('meta.total', 0);
    }

    #[DataProvider('invalidSearchQueries')]
    public function test_invalid_search_queries_return_validation_errors(string $query): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/clients?'.$query)
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonValidationErrors(['query']);
    }

    /** @return array<string, array{string}> */
    public static function invalidSearchQueries(): array
    {
        return [
            'array' => [http_build_query(['query' => ['search']])],
            'nested array' => [http_build_query(['query' => ['value' => ['search']]])],
            'too long' => [http_build_query(['query' => str_repeat('x', 256)])],
        ];
    }

    #[DataProvider('invalidPagination')]
    public function test_invalid_pagination_returns_portuguese_json_errors(string $query, string $field, string $message): void
    {
        Sanctum::actingAs(User::factory()->create());
        $clientCount = Client::query()->count();

        $this->getJson('/api/v1/clients?'.$query)
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonValidationErrors([$field])
            ->assertJsonPath('errors.'.$field.'.0', $message);

        $this->assertSame($clientCount, Client::query()->count());
    }

    /** @return array<string, array{string, string, string}> */
    public static function invalidPagination(): array
    {
        $cases = [
            'page too large' => ['page=2147483648', 'page', 'O campo página não pode ser superior a 2147483647.'],
            'per_page too large' => ['per_page=101', 'per_page', 'O campo itens por página não pode ser superior a 100.'],
        ];

        foreach (['page' => 'página', 'per_page' => 'itens por página'] as $field => $label) {
            foreach (['zero' => '0', 'negative' => '-1'] as $case => $value) {
                $cases[$field.' '.$case] = [$field.'='.$value, $field, 'O campo '.$label.' deve ser pelo menos 1.'];
            }

            foreach (['text' => 'abc', 'decimal' => '1.5', 'empty' => '', 'array' => ['1']] as $case => $value) {
                $cases[$field.' '.$case] = [http_build_query([$field => $value]), $field, 'O campo '.$label.' deve ser um número inteiro.'];
            }
        }

        return $cases;
    }

    #[DataProvider('unauthenticatedRequests')]
    public function test_missing_or_invalid_tokens_do_not_expose_clients(?string $token, ?string $accept): void
    {
        Client::factory()->create();
        $headers = [];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }
        if ($accept !== null) {
            $headers['Accept'] = $accept;
        }

        $this->get('/api/v1/clients', $headers)->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeaderMissing('Location')->assertJsonMissingPath('data');
    }

    /** @return array<string, array{string|null, string|null}> */
    public static function unauthenticatedRequests(): array
    {
        return [
            'no token or Accept' => [null, null],
            'HTML Accept' => [null, 'text/html'],
            'invalid token' => ['invalid-client-token', 'application/json'],
        ];
    }
}
