<?php

declare(strict_types=1);

namespace Tests\Feature\Clients;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Clients\Repositories\Contracts\ClientRepositoryContract;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DestroyClientTest extends TestCase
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

    public function test_a_real_token_can_delete_only_the_requested_client_without_quotes(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('delete-client');
        $client = Client::factory()->for($user)->create();
        $otherClient = Client::factory()->for($user)->create()->refresh();
        $quote = Quote::factory()->for($otherClient)->create()->refresh();
        $otherAttributes = $otherClient->getAttributes();
        $quoteAttributes = $quote->getAttributes();
        $clientCount = Client::query()->count();
        $quoteCount = Quote::query()->count();

        $this->deleteJson('/api/v1/clients/'.$client->id, ['id' => $otherClient->id], [
            'Authorization' => 'Bearer '.$token->plainTextToken,
        ])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson(['message' => 'Cliente excluído com sucesso.']);

        $this->assertDatabaseMissing('clients', ['id' => $client->id]);
        $this->assertSame($clientCount - 1, Client::query()->count());
        $this->assertSame($quoteCount, Quote::query()->count());
        $this->assertSame($otherAttributes, $otherClient->fresh()->getAttributes());
        $this->assertSame($quoteAttributes, $quote->fresh()->getAttributes());
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->accessToken->id]);
    }

    public function test_a_client_with_only_the_required_name_can_be_deleted(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create([
            'document' => null,
            'email' => null,
            'phone' => null,
            'address' => null,
        ]);

        $this->deleteJson('/api/v1/clients/'.$client->id)->assertOk();

        $this->assertDatabaseMissing('clients', ['id' => $client->id]);
    }

    #[DataProvider('linkedQuoteStates')]
    public function test_a_client_with_quotes_cannot_be_deleted_regardless_of_work_status(string $status): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create()->refresh();
        $quote = Quote::factory()->for($client)->create(['work_status' => $status])->refresh();
        $attributes = $client->getAttributes();
        $quoteAttributes = $quote->getAttributes();
        $clientCount = Client::query()->count();
        $quoteCount = Quote::query()->count();

        $this->deleteJson('/api/v1/clients/'.$client->id, ['force' => true, 'quotes' => []])
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson([
                'message' => 'Não é possível excluir um cliente com orçamentos vinculados.',
                'errors' => ['client' => ['Não é possível excluir um cliente com orçamentos vinculados.']],
            ]);

        $this->assertSame($attributes, $client->fresh()->getAttributes());
        $this->assertSame($quoteAttributes, $quote->fresh()->getAttributes());
        $this->assertSame($clientCount, Client::query()->count());
        $this->assertSame($quoteCount, Quote::query()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function linkedQuoteStates(): array
    {
        return ['open' => ['open'], 'completed' => ['completed']];
    }

    public function test_a_deleted_client_cannot_be_retrieved_or_deleted_again(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create();

        $this->deleteJson('/api/v1/clients/'.$client->id)->assertOk();

        $this->getJson('/api/v1/clients/'.$client->id)
            ->assertNotFound()
            ->assertExactJson(['message' => 'Cliente não encontrado.']);

        $this->deleteJson('/api/v1/clients/'.$client->id)
            ->assertNotFound()
            ->assertExactJson(['message' => 'Cliente não encontrado.']);
    }

    public function test_an_unknown_client_returns_404_without_changing_the_database(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $missingId = ((int) Client::query()->max('id')) + 1;
        $clientCount = Client::query()->count();

        $this->deleteJson('/api/v1/clients/'.$missingId)
            ->assertNotFound()
            ->assertExactJson(['message' => 'Cliente não encontrado.']);

        $this->assertSame($clientCount, Client::query()->count());
    }

    public function test_a_zero_padded_existing_id_resolves_and_deletes_the_client(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create()->refresh();
        $this->deleteJson('/api/v1/clients/0'.$client->id)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson(['message' => 'Cliente excluído com sucesso.']);

        $this->assertDatabaseMissing('clients', ['id' => $client->id]);
    }

    #[DataProvider('invalidIdentifiers')]
    public function test_invalid_or_out_of_range_identifiers_return_404_without_deleting_clients(string $id): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create();
        $clientCount = Client::query()->count();

        $this->deleteJson('/api/v1/clients/'.$id)
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json');

        $this->assertSame($clientCount, Client::query()->count());
        $this->assertDatabaseHas('clients', ['id' => $client->id]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidIdentifiers(): array
    {
        return [
            'zero' => ['0'],
            'negative' => ['-1'],
            'text' => ['invalid'],
            'decimal' => ['1.5'],
            'overflow' => ['9223372036854775808'],
            'very large number' => [str_repeat('9', 100)],
        ];
    }

    #[DataProvider('invalidAuthenticationStates')]
    public function test_missing_or_invalid_authentication_cannot_delete_clients(string $state): void
    {
        $client = Client::factory()->create()->refresh();
        $attributes = $client->getAttributes();
        $headers = [];

        if ($state !== 'missing') {
            $token = User::factory()->create()->createToken('delete-client', ['*'], $state === 'expired' ? now()->subMinute() : null);

            if ($state === 'revoked') {
                $token->accessToken->delete();
            }

            $headers['Authorization'] = 'Bearer '.$token->plainTextToken.($state === 'tampered' ? 'tampered' : '');
        }

        $this->deleteJson('/api/v1/clients/'.$client->id, [], $headers)
            ->assertUnauthorized()
            ->assertJsonMissingPath('data');

        $this->assertSame($attributes, $client->fresh()->getAttributes());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidAuthenticationStates(): array
    {
        return ['missing' => ['missing'], 'tampered' => ['tampered'], 'expired' => ['expired'], 'revoked' => ['revoked']];
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[DataProvider('nonJsonAcceptHeaders')]
    public function test_success_not_found_and_linked_quotes_responses_are_json_without_json_accept(array $headers): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create();

        $this->delete('/api/v1/clients/'.$client->id, [], $headers)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson(['message' => 'Cliente excluído com sucesso.']);

        $this->delete('/api/v1/clients/'.$client->id, [], $headers)
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson(['message' => 'Cliente não encontrado.']);

        $protectedClient = Client::factory()->for($user)->create();
        Quote::factory()->for($protectedClient)->create();

        $this->delete('/api/v1/clients/'.$protectedClient->id, [], $headers)
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonValidationErrors(['client']);

        $this->assertDatabaseHas('clients', ['id' => $protectedClient->id]);
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[DataProvider('nonJsonAcceptHeaders')]
    public function test_unauthenticated_requests_return_json_without_json_accept(array $headers): void
    {
        $client = Client::factory()->create();

        $this->delete('/api/v1/clients/'.$client->id, [], $headers)
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeaderMissing('Location');

        $this->assertDatabaseHas('clients', ['id' => $client->id]);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public static function nonJsonAcceptHeaders(): array
    {
        return ['without Accept' => [[]], 'HTML Accept' => [['Accept' => 'text/html']]];
    }

    public function test_a_failure_after_deletion_rolls_back_the_record(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create()->refresh();
        $attributes = $client->getAttributes();
        $repository = Mockery::mock(ClientRepositoryContract::class);
        $repository->shouldReceive('findByIdForUpdateOrFail')->once()->with($client->id)->andReturn($client);
        $repository->shouldReceive('hasQuotes')->once()->with($client)->andReturnFalse();
        $repository->shouldReceive('delete')->once()->with($client)->andReturnUsing(function (Client $client): void {
            $client->delete();

            throw new RuntimeException('Simulated deletion failure.');
        });
        $this->instance(ClientRepositoryContract::class, $repository);
        $this->withoutExceptionHandling();

        try {
            $this->deleteJson('/api/v1/clients/'.$client->id);
            $this->fail('The simulated deletion failure must propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated deletion failure.', $exception->getMessage());
        }

        $this->assertSame($attributes, Client::query()->findOrFail($client->id)->getAttributes());
    }
}
