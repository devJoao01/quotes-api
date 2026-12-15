<?php

declare(strict_types=1);

namespace Tests\Feature\Clients;

use App\Models\User;
use App\Modules\Clients\Models\Client;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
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
        $token = User::factory()->create()->createToken('list-clients');
        $term = (string) Str::uuid();
        $client = Client::factory()->create([
            'name' => 'Cliente '.$term,
            'document' => null,
            'email' => null,
            'phone' => null,
            'address' => null,
        ]);
        $clientCount = Client::query()->count();
        $attributes = $client->refresh()->getAttributes();

        $this->getJson('/api/v1/clients?'.http_build_query(['search' => $term]), [
            'Authorization' => 'Bearer '.$token->plainTextToken,
        ])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0', [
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
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.per_page', 15)
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonStructure(['links' => ['first', 'last', 'prev', 'next'], 'meta']);

        $this->assertSame($clientCount, Client::query()->count());
        $this->assertSame($attributes, $client->fresh()->getAttributes());
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->accessToken->id]);
    }

    public function test_listing_without_filters_returns_fifteen_clients_per_page(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $clientCount = Client::query()->count();
        Client::factory()->count(16)->create();

        $this->getJson('/api/v1/clients')
            ->assertOk()
            ->assertJsonCount(15, 'data')
            ->assertJsonPath('meta.total', $clientCount + 16)
            ->assertJsonPath('meta.per_page', 15)
            ->assertJsonPath('meta.current_page', 1);
    }

    public function test_clients_are_ordered_by_name_and_id_and_filters_are_kept_in_page_links(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $term = (string) Str::uuid();
        $last = Client::factory()->create(['name' => 'Z '.$term]);
        $first = Client::factory()->create(['name' => 'A '.$term]);
        $second = Client::factory()->create(['name' => $first->name]);
        $query = ['search' => $term, 'per_page' => 2, 'ignored' => 'not-in-links'];

        $response = $this->getJson('/api/v1/clients?'.http_build_query($query))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $first->id)
            ->assertJsonPath('data.1.id', $second->id)
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.last_page', 2);

        parse_str(parse_url($response->json('links.next'), PHP_URL_QUERY), $nextPageQuery);
        $this->assertSame(['search' => $term, 'per_page' => '2', 'page' => '2'], $nextPageQuery);

        $this->getJson('/api/v1/clients?'.http_build_query($nextPageQuery))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $last->id)
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('links.next', null);
    }

    #[DataProvider('searchableFields')]
    public function test_search_is_partial_and_case_insensitive(string $field): void
    {
        Sanctum::actingAs(User::factory()->create());
        $term = (string) Str::uuid();
        $client = Client::factory()->create([$field => 'prefix-'.$term.'-suffix']);
        Client::factory()->create();

        $this->getJson('/api/v1/clients?'.http_build_query(['search' => strtoupper($term)]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $client->id)
            ->assertJsonPath('meta.total', 1);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function searchableFields(): array
    {
        return ['name' => ['name'], 'email' => ['email'], 'document' => ['document']];
    }

    #[DataProvider('documentSearches')]
    public function test_document_search_accepts_masked_and_compact_values_without_modifying_the_client(string $document, string $search): void
    {
        Sanctum::actingAs(User::factory()->create());
        $client = Client::factory()->create(['document' => $document])->refresh();
        $attributes = $client->getAttributes();
        $count = Client::query()->count();

        $response = $this->getJson('/api/v1/clients?'.http_build_query(['search' => $search]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $client->id)
            ->assertJsonPath('data.0.document', $document)
            ->assertJsonPath('meta.total', 1);

        parse_str(parse_url($response->json('links.first'), PHP_URL_QUERY), $query);
        $this->assertSame(trim($search), $query['search']);
        $this->assertSame($attributes, $client->fresh()->getAttributes());
        $this->assertSame($count, Client::query()->count());
    }

    /** @return array<string, array{string, string}> */
    public static function documentSearches(): array
    {
        return [
            'masked CPF' => ['52998224725', '529.982.247-25'],
            'compact CPF' => ['52998224725', '52998224725'],
            'partial compact CPF' => ['52998224725', '529982'],
            'leading zero CPF' => ['01234567890', '012.345.678-90'],
            'masked numeric CNPJ' => ['11222333000181', '11.222.333/0001-81'],
            'compact numeric CNPJ' => ['11222333000181', '11222333000181'],
            'masked alphanumeric CNPJ' => ['12ABC34501DE35', '12.ABC.345/01DE-35'],
            'lowercase compact CNPJ' => ['12ABC34501DE35', '12abc34501de35'],
            'padded lowercase masked CNPJ' => ['12ABC34501DE35', ' 12.abc.345/01de-35 '],
            'legacy masked document' => ['529.982.247-25', '529.982.247-25'],
        ];
    }

    public function test_document_normalization_does_not_replace_the_original_name_or_email_search(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $search = '529.982.247-25';
        $documentMatch = Client::factory()->create(['document' => '52998224725']);
        $nameMatch = Client::factory()->create(['name' => 'Contato '.$search]);
        $emailMatch = Client::factory()->create(['email' => $search.'@example.test']);
        Client::factory()->create(['name' => 'Contato 529X982X247-25', 'email' => '529X982X247-25@example.test']);

        $response = $this->getJson('/api/v1/clients?'.http_build_query(['search' => $search]))
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.total', 3);

        $this->assertEqualsCanonicalizing(
            [$documentMatch->id, $nameMatch->id, $emailMatch->id],
            array_column($response->json('data'), 'id'),
        );
    }

    public function test_search_trims_whitespace_and_supports_accented_text(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $term = 'São José '.Str::uuid();
        $client = Client::factory()->create(['name' => $term]);

        $this->getJson('/api/v1/clients?'.http_build_query(['search' => '  '.mb_strtoupper($term).'  ']))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $client->id);
    }

    #[DataProvider('literalSearchCharacters')]
    public function test_search_treats_special_characters_as_literal_text(string $character): void
    {
        Sanctum::actingAs(User::factory()->create());
        $term = (string) Str::uuid();
        $search = $term.$character;
        $client = Client::factory()->create(['name' => 'Cliente '.$search.' final']);
        Client::factory()->create(['name' => 'Cliente '.$term.'X final']);

        $this->getJson('/api/v1/clients?'.http_build_query(['search' => $search]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $client->id)
            ->assertJsonPath('meta.total', 1);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function literalSearchCharacters(): array
    {
        return [
            'percent' => ['%'],
            'underscore' => ['_'],
            'backslash' => ['\\'],
            'SQL-like input' => ["' OR 1=1 --"],
            'zero' => ['0'],
        ];
    }

    public function test_search_accepts_255_characters(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $term = str_repeat('á', 219).Str::uuid();
        $client = Client::factory()->create(['name' => $term]);

        $this->getJson('/api/v1/clients?'.http_build_query(['search' => $term]))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $client->id);
    }

    public function test_a_search_without_matches_returns_an_empty_paginated_collection(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/clients?'.http_build_query(['search' => (string) Str::uuid()]))
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.last_page', 1)
            ->assertJsonPath('links.next', null)
            ->assertJsonPath('message', 'Clientes consultados com sucesso.');
    }

    public function test_an_empty_search_does_not_filter_clients(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Client::factory()->create();
        $clientCount = Client::query()->count();

        foreach (['', '   '] as $search) {
            $this->getJson('/api/v1/clients?'.http_build_query(['search' => $search]))
                ->assertOk()
                ->assertJsonPath('meta.total', $clientCount);
        }
    }

    public function test_a_page_beyond_the_last_returns_no_clients_but_preserves_the_total(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $term = (string) Str::uuid();
        Client::factory()->create(['name' => $term]);

        $this->getJson('/api/v1/clients?'.http_build_query(['search' => $term, 'page' => 2147483647]))
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.current_page', 2147483647)
            ->assertJsonPath('links.next', null);
    }

    public function test_the_maximum_page_size_is_accepted(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/clients?per_page=100')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 100);
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_return_portuguese_json_errors(string $query, string $field, string $message): void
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

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function invalidFilters(): array
    {
        $cases = [
            'search array' => ['search[]=text', 'search', 'O campo busca deve ser uma string.'],
            'search too long' => [http_build_query(['search' => str_repeat('á', 256)]), 'search', 'O campo busca não pode ser superior a 255 caracteres.'],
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

        $this->get('/api/v1/clients', $headers)
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeaderMissing('Location')
            ->assertJsonMissingPath('data');
    }

    /**
     * @return array<string, array{string|null, string|null}>
     */
    public static function unauthenticatedRequests(): array
    {
        return [
            'no token or Accept' => [null, null],
            'HTML Accept' => [null, 'text/html'],
            'invalid token' => ['invalid-client-token', 'application/json'],
        ];
    }
}
