<?php

declare(strict_types=1);

namespace Tests\Feature\Clients;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class ShowClientTest extends TestCase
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

    public function test_a_real_token_can_retrieve_only_the_requested_client_without_changing_records(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('show-client');
        $client = Client::factory()->for($user)->create([
            'name' => 'João da Conceição',
            'document' => '12.345.678/0001-00',
            'email' => 'joao@example.test',
            'phone' => '+55 (11) 99999-1234',
            'address' => "Rua São José, 123\nSão Paulo — SP",
        ])->refresh();
        $otherClient = Client::factory()->for($user)->create()->refresh();
        Quote::factory()->for($client)->create();
        $clientCount = Client::query()->count();
        $quoteCount = Quote::query()->count();
        $attributes = $client->getAttributes();
        $otherAttributes = $otherClient->getAttributes();

        $response = $this->getJson('/api/v1/clients/'.$client->id, [
            'Authorization' => 'Bearer '.$token->plainTextToken,
        ]);

        $this->assertClientResponse($response, $client);
        $response->assertJsonMissingPath('data.quotes');
        $this->assertSame($clientCount, Client::query()->count());
        $this->assertSame($quoteCount, Quote::query()->count());
        $this->assertSame($attributes, $client->fresh()->getAttributes());
        $this->assertSame($otherAttributes, $otherClient->fresh()->getAttributes());
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->accessToken->id]);
    }

    public function test_show_loads_the_client_only_once_through_route_model_binding(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create()->refresh();

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $this->assertClientResponse($this->getJson('/api/v1/clients/'.$client->id), $client);

            $clientQueries = array_filter(
                DB::getQueryLog(),
                static fn (array $query): bool => str_starts_with(strtolower($query['query']), 'select')
                    && str_contains($query['query'], 'from "clients"'),
            );

            $this->assertCount(1, $clientQueries);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_optional_fields_are_returned_as_null(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create([
            'document' => null,
            'email' => null,
            'phone' => null,
            'address' => null,
        ])->refresh();

        $this->assertClientResponse($this->getJson('/api/v1/clients/'.$client->id), $client);
    }

    public function test_an_unknown_client_returns_a_portuguese_not_found_response(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $missingId = ((int) Client::query()->max('id')) + 1;
        $clientCount = Client::query()->count();

        $this->getJson('/api/v1/clients/'.$missingId)
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson(['message' => 'Cliente não encontrado.']);

        $this->assertSame($clientCount, Client::query()->count());
    }

    public function test_a_zero_padded_existing_id_resolves_the_same_client(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create()->refresh();
        $attributes = $client->getAttributes();

        $this->assertClientResponse($this->getJson('/api/v1/clients/0'.$client->id), $client);

        $this->assertSame($attributes, $client->fresh()->getAttributes());
    }

    #[DataProvider('invalidIdentifiers')]
    public function test_invalid_or_out_of_range_identifiers_return_json_not_found_instead_of_server_errors(string $id): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/clients/'.$id)
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonMissingPath('data');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidIdentifiers(): array
    {
        return [
            'zero' => ['0'],
            'negative' => ['-1'],
            'text' => ['not-a-client'],
            'decimal' => ['1.5'],
            'above bigint range' => ['9223372036854775808'],
            'very large number' => [str_repeat('9', 100)],
        ];
    }

    #[DataProvider('invalidAuthenticationStates')]
    public function test_invalid_authentication_cannot_retrieve_client_data(string $state): void
    {
        $client = Client::factory()->create();
        $headers = [];

        if ($state !== 'missing') {
            $token = User::factory()->create()->createToken(
                'show-client-'.$state,
                ['*'],
                $state === 'expired' ? now()->subMinute() : null,
            );

            if ($state === 'revoked') {
                $token->accessToken->delete();
            }

            $headers['Authorization'] = 'Bearer '.$token->plainTextToken.($state === 'tampered' ? 'tampered' : '');
        }

        $this->getJson('/api/v1/clients/'.$client->id, $headers)
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeaderMissing('Location')
            ->assertJsonMissingPath('data');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidAuthenticationStates(): array
    {
        return [
            'missing' => ['missing'],
            'tampered' => ['tampered'],
            'expired' => ['expired'],
            'revoked' => ['revoked'],
        ];
    }

    public function test_an_unauthenticated_request_cannot_discover_whether_a_numeric_id_exists(): void
    {
        $missingId = ((int) Client::query()->max('id')) + 1;

        $this->getJson('/api/v1/clients/'.$missingId)
            ->assertUnauthorized()
            ->assertJsonMissingPath('data');
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[DataProvider('nonJsonAcceptHeaders')]
    public function test_success_and_missing_client_responses_are_json_without_json_accept(array $headers): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create()->refresh();
        $missingId = ((int) Client::query()->max('id')) + 1;

        $this->assertClientResponse($this->get('/api/v1/clients/'.$client->id, $headers), $client);

        $this->get('/api/v1/clients/'.$missingId, $headers)
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson(['message' => 'Cliente não encontrado.']);
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[DataProvider('nonJsonAcceptHeaders')]
    public function test_unauthenticated_requests_return_json_without_json_accept(array $headers): void
    {
        $client = Client::factory()->create();

        $this->get('/api/v1/clients/'.$client->id, $headers)
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeaderMissing('Location')
            ->assertJsonMissingPath('data');
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function nonJsonAcceptHeaders(): array
    {
        return ['without Accept' => [[]], 'HTML Accept' => [['Accept' => 'text/html']]];
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertClientResponse(TestResponse $response, Client $client): void
    {
        $response->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson([
                'data' => [
                    'id' => $client->id,
                    'name' => $client->name,
                    'document' => $client->document,
                    'email' => $client->email,
                    'phone' => $client->phone,
                    'address' => $client->address,
                    'created_at' => $client->created_at->toIso8601String(),
                    'updated_at' => $client->updated_at->toIso8601String(),
                ],
                'message' => 'Cliente consultado com sucesso.',
            ]);
    }
}
