<?php

declare(strict_types=1);

namespace Tests\Feature\Clients;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ClientHttpContractTest extends TestCase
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

    #[DataProvider('clientEndpoints')]
    public function test_invalid_numeric_identifiers_keep_the_localized_404_contract(string $method): void
    {
        Sanctum::actingAs(User::factory()->create());

        foreach (['0', '9223372036854775808', str_repeat('9', 100)] as $id) {
            $this->json($method, '/api/v1/clients/'.$id, ['name' => 'Cliente'])
                ->assertNotFound()
                ->assertHeader('Content-Type', 'application/json')
                ->assertExactJson(['message' => 'Cliente não encontrado.']);
        }
    }

    #[DataProvider('clientEndpoints')]
    public function test_authentication_runs_before_identifier_and_body_validation(string $method): void
    {
        foreach (['0', '9223372036854775808'] as $id) {
            $this->json($method, '/api/v1/clients/'.$id, ['email' => 'invalid-email'])
                ->assertUnauthorized()
                ->assertHeader('Content-Type', 'application/json')
                ->assertHeaderMissing('Location');
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function clientEndpoints(): array
    {
        return ['show' => ['GET'], 'update' => ['PATCH'], 'destroy' => ['DELETE']];
    }

    public function test_patch_binding_resolves_the_client_before_field_validation(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create()->refresh();
        $attributes = $client->getAttributes();
        $missingId = ((int) Client::query()->max('id')) + 1;

        foreach (['0', '9223372036854775808', (string) $missingId] as $id) {
            $this->patchJson('/api/v1/clients/'.$id, ['email' => 'invalid-email'])
                ->assertNotFound()
                ->assertExactJson(['message' => 'Cliente não encontrado.']);
        }

        $this->patchJson('/api/v1/clients/'.$client->id, ['email' => 'invalid-email'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertSame($attributes, $client->fresh()->getAttributes());
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[DataProvider('clientEndpointsAndAcceptHeaders')]
    public function test_client_errors_are_json_without_json_accept(string $method, array $headers): void
    {
        Sanctum::actingAs(User::factory()->create());
        $missingId = ((int) Client::query()->max('id')) + 1;
        $this->withHeaders($headers);

        foreach (['0', '9223372036854775808', (string) $missingId] as $id) {
            $this->{strtolower($method)}('/api/v1/clients/'.$id)
                ->assertNotFound()
                ->assertHeader('Content-Type', 'application/json')
                ->assertHeaderMissing('Location')
                ->assertExactJson(['message' => 'Cliente não encontrado.']);
        }
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[DataProvider('clientEndpointsAndAcceptHeaders')]
    public function test_unauthenticated_identifier_errors_are_json_without_json_accept(string $method, array $headers): void
    {
        $this->withHeaders($headers)->{strtolower($method)}('/api/v1/clients/0')
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeaderMissing('Location');
    }

    /**
     * @return array<string, array{string, array<string, string>}>
     */
    public static function clientEndpointsAndAcceptHeaders(): array
    {
        $cases = [];

        foreach (['GET', 'PATCH', 'DELETE'] as $method) {
            $cases[$method.' without Accept'] = [$method, []];
            $cases[$method.' HTML Accept'] = [$method, ['Accept' => 'text/html']];
        }

        return $cases;
    }

    public function test_an_unknown_api_route_is_not_reported_as_a_missing_client(): void
    {
        $response = $this->getJson('/api/v1/__contract/missing-route')->assertNotFound();

        $this->assertNotSame('Cliente não encontrado.', $response->json('message'));
    }

    public function test_out_of_range_identifiers_are_rejected_before_querying_clients(): void
    {
        Sanctum::actingAs(User::factory()->create());
        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            foreach (['0', '000', '9223372036854775808', '0009223372036854775808', str_repeat('9', 100)] as $id) {
                foreach (['GET', 'PATCH', 'DELETE'] as $method) {
                    $this->json($method, '/api/v1/clients/'.$id)
                        ->assertNotFound()
                        ->assertExactJson(['message' => 'Cliente não encontrado.']);
                }

                $this->getJson('/api/v1/clients/'.$id.'/quotes')
                    ->assertNotFound()
                    ->assertExactJson(['message' => 'Cliente não encontrado.']);
            }

            $clientQueries = array_filter(DB::getQueryLog(), static fn (array $query): bool => str_contains($query['query'], 'from "clients"'));
            $this->assertCount(0, $clientQueries);
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    public function test_the_full_bigint_limit_and_leading_zeros_remain_valid(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create(['id' => PHP_INT_MAX]);

        foreach ([(string) $client->id, '000'.$client->id] as $id) {
            $this->getJson('/api/v1/clients/'.$id)
                ->assertOk()
                ->assertJsonPath('data.id', PHP_INT_MAX);

            $this->getJson('/api/v1/clients/'.$id.'/quotes')
                ->assertOk()
                ->assertJsonPath('data', []);
        }
    }

    public function test_a_plain_404_is_not_reported_as_a_missing_client(): void
    {
        Route::get('api/v1/__contract/plain-404', function (): never {
            abort(404);
        });

        $response = $this->getJson('/api/v1/__contract/plain-404')->assertNotFound();

        $this->assertNotSame('Cliente não encontrado.', $response->json('message'));
    }

    /**
     * @param  class-string<Model>  $model
     */
    #[DataProvider('unrelatedModels')]
    public function test_other_models_are_not_reported_as_missing_clients(string $model): void
    {
        Route::get('api/v1/clients/__contract/other-model', function () use ($model): never {
            throw (new ModelNotFoundException)->setModel($model);
        });

        $response = $this->getJson('/api/v1/clients/__contract/other-model')->assertNotFound();

        $this->assertNotSame('Cliente não encontrado.', $response->json('message'));
    }

    /**
     * @return array<string, array{class-string<Model>}>
     */
    public static function unrelatedModels(): array
    {
        return ['quote' => [Quote::class], 'user' => [User::class]];
    }

    public function test_client_not_found_rendering_does_not_change_web_responses(): void
    {
        Route::get('__contract/web-missing-client', function (): never {
            throw (new ModelNotFoundException)->setModel(Client::class);
        });

        $response = $this->getJson('/__contract/web-missing-client')->assertNotFound();

        $this->assertNotSame('Cliente não encontrado.', $response->json('message'));
    }

    public function test_other_unique_constraints_are_not_reported_as_duplicate_client_documents(): void
    {
        config(['app.debug' => false]);
        $user = User::factory()->create();

        Route::post('api/v1/__contract/duplicate-user', function () use ($user): void {
            DB::transaction(fn () => User::factory()->create(['email' => $user->email]));
        });

        $this->postJson('/api/v1/__contract/duplicate-user')
            ->assertInternalServerError()
            ->assertJsonMissingPath('errors.document');
    }

    public function test_duplicate_client_document_rendering_does_not_change_web_responses(): void
    {
        config(['app.debug' => false]);
        $client = Client::factory()->create();

        Route::post('__contract/web-duplicate-client', function () use ($client): void {
            DB::transaction(fn () => Client::factory()->for($client->user)->create(['document' => $client->document]));
        });

        $this->postJson('/__contract/web-duplicate-client')
            ->assertInternalServerError()
            ->assertJsonMissingPath('errors.document');
    }

    public function test_unexpected_errors_are_not_converted_into_client_not_found_responses(): void
    {
        config(['app.debug' => false]);
        Route::get('api/v1/__contract/unexpected-error', function (): never {
            throw new RuntimeException('Simulated unexpected error.');
        });

        $response = $this->getJson('/api/v1/__contract/unexpected-error')->assertInternalServerError();

        $this->assertNotSame('Cliente não encontrado.', $response->json('message'));
    }
}
