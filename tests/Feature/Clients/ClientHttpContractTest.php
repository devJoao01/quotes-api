<?php

declare(strict_types=1);

namespace Tests\Feature\Clients;

use App\Models\User;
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

    public function test_patch_field_validation_still_precedes_identifier_resolution(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $client = Client::factory()->create()->refresh();
        $attributes = $client->getAttributes();
        $missingId = ((int) Client::query()->max('id')) + 1;

        foreach (['0', '0'.$client->id, '9223372036854775808', (string) $missingId] as $id) {
            $this->patchJson('/api/v1/clients/'.$id, ['email' => 'invalid-email'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['email']);
        }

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

    public function test_unexpected_errors_are_not_converted_into_client_not_found_responses(): void
    {
        config(['app.debug' => false]);
        Route::get('api/v1/__contract/unexpected-error', function (): never {
            throw new RuntimeException('Simulated unexpected error.');
        });

        $response = $this->getJson('/api/v1/__contract/unexpected-error')->assertStatus(500);

        $this->assertNotSame('Cliente não encontrado.', $response->json('message'));
    }
}
