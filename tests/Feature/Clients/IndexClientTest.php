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
        $client = Client::factory()->create([
            'document' => null, 'email' => null, 'phone' => null, 'address' => null,
        ])->refresh();
        $orderedIds = Client::query()->orderBy('name')->orderBy('id')->pluck('id')->all();
        $index = array_search($client->id, $orderedIds, true);
        $page = intdiv($index, 15) + 1;
        $attributes = $client->getAttributes();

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

        $this->assertSame(count($orderedIds), Client::query()->count());
        $this->assertSame($attributes, $client->fresh()->getAttributes());
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->accessToken->id]);
    }

    public function test_listing_returns_fifteen_clients_per_page(): void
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

    public function test_clients_are_ordered_by_name_and_id_and_page_links_keep_only_pagination(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $name = 'Cliente '.Str::uuid();
        $first = Client::factory()->create(['name' => $name]);
        $second = Client::factory()->create(['name' => $name]);
        Client::factory()->create();
        $expectedIds = Client::query()->orderBy('name')->orderBy('id')->pluck('id')->all();
        $this->assertLessThan(array_search($second->id, $expectedIds, true), array_search($first->id, $expectedIds, true));

        $response = $this->getJson('/api/v1/clients?per_page=2&ignored=not-in-links')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', count($expectedIds))
            ->assertJsonPath('meta.last_page', (int) ceil(count($expectedIds) / 2));
        $this->assertSame(array_slice($expectedIds, 0, 2), array_column($response->json('data'), 'id'));

        parse_str(parse_url($response->json('links.next'), PHP_URL_QUERY), $nextPageQuery);
        $this->assertSame(['per_page' => '2', 'page' => '2'], $nextPageQuery);
        $next = $this->getJson('/api/v1/clients?'.http_build_query($nextPageQuery))
            ->assertOk()
            ->assertJsonPath('meta.current_page', 2);
        $this->assertSame(array_slice($expectedIds, 2, 2), array_column($next->json('data'), 'id'));
    }

    public function test_a_page_beyond_the_last_returns_no_clients_but_preserves_the_total(): void
    {
        Sanctum::actingAs(User::factory()->create());
        Client::factory()->create();
        $clientCount = Client::query()->count();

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
