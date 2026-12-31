<?php

declare(strict_types=1);

namespace Tests\Feature\Clients;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class StoreClientTest extends TestCase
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

    public function test_a_real_token_can_create_a_client_with_all_fields(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('create-client');
        $clientCount = Client::query()->count();
        $payload = [
            'name' => 'João da Conceição',
            'document' => '11.222.333/0001-81',
            'email' => 'joao@example.test',
            'phone' => '+55 (11) 99999-1234',
            'address' => "Rua São José, 123\nSão Paulo — SP",
        ];

        $response = $this->postJson('/api/v1/clients', $payload, [
            'Authorization' => 'Bearer '.$token->plainTextToken,
        ]);

        $this->assertCreatedClient($response, array_replace($payload, ['document' => '11222333000181', 'phone' => '11999991234']));
        $this->assertSame($clientCount + 1, Client::query()->count());
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->accessToken->id]);
    }

    public function test_a_duplicate_document_returns_a_localized_422_without_creating_a_client(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        config(['app.debug' => true]);
        $this->withoutExceptionHandling([ValidationException::class]);
        $client = Client::factory()->for($user)->create()->refresh();
        $attributes = $client->getAttributes();
        $clientCount = Client::query()->count();

        $this->post('/api/v1/clients', [
            'name' => 'Não deve persistir',
            'document' => $client->document,
        ], ['Accept' => 'text/html'])
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson([
                'message' => 'O campo CPF/CNPJ já está sendo utilizado.',
                'errors' => ['document' => ['O campo CPF/CNPJ já está sendo utilizado.']],
            ]);

        $this->assertSame($clientCount, Client::query()->count());
        $this->assertSame($attributes, $client->fresh()->getAttributes());
    }

    public function test_only_name_is_required_and_missing_optional_fields_return_null(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $clientCount = Client::query()->count();
        $payload = ['name' => 'Cliente sem dados opcionais'];

        $this->assertCreatedClient($this->postJson('/api/v1/clients', $payload), $payload);

        $this->assertSame($clientCount + 1, Client::query()->count());
    }

    #[DataProvider('emptyOptionalValues')]
    public function test_optional_null_or_empty_values_are_stored_and_returned_as_null(?string $value): void
    {
        Sanctum::actingAs(User::factory()->create());
        $clientCount = Client::query()->count();
        $payload = array_fill_keys(['document', 'email', 'phone', 'address'], $value);
        $payload['name'] = 'Cliente com campos vazios';

        $this->assertCreatedClient($this->postJson('/api/v1/clients', $payload), ['name' => $payload['name']]);

        $this->assertSame($clientCount + 1, Client::query()->count());
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function emptyOptionalValues(): array
    {
        return ['null' => [null], 'empty string' => [''], 'whitespace' => ['   ']];
    }

    #[DataProvider('authenticationCases')]
    public function test_missing_or_invalid_authentication_returns_json_without_creating_a_client(bool $invalidToken): void
    {
        $clientCount = Client::query()->count();
        $headers = [];

        if ($invalidToken) {
            $token = User::factory()->create()->createToken('invalid-client-token');
            $headers['Authorization'] = 'Bearer '.$token->plainTextToken.'tampered';
        }

        $this->postJson('/api/v1/clients', ['name' => 'Cliente não autorizado'], $headers)
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeaderMissing('Location')
            ->assertJsonStructure(['message']);

        $this->assertSame($clientCount, Client::query()->count());
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function authenticationCases(): array
    {
        return ['missing token' => [false], 'invalid token' => [true]];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('invalidPayloads')]
    public function test_invalid_payloads_return_portuguese_validation_errors_without_creating_clients(
        array $payload,
        string $field,
        string $message,
    ): void {
        Sanctum::actingAs(User::factory()->create());
        $clientCount = Client::query()->count();

        $response = $this->postJson('/api/v1/clients', $payload)
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonValidationErrors([$field]);

        $this->assertContains($message, $response->json('errors.'.$field));
        $this->assertSame($clientCount, Client::query()->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidPayloads(): array
    {
        $cases = [
            'missing name' => [[], 'name', 'O campo nome é obrigatório.'],
            'null name' => [['name' => null], 'name', 'O campo nome é obrigatório.'],
            'empty name' => [['name' => ''], 'name', 'O campo nome é obrigatório.'],
            'whitespace name' => [['name' => '   '], 'name', 'O campo nome é obrigatório.'],
            'invalid email' => [['name' => 'Cliente', 'email' => 'invalid-email'], 'email', 'O campo email deve ser um endereço de e-mail válido.'],
        ];

        foreach (['name' => 'nome', 'document' => 'CPF/CNPJ', 'email' => 'email', 'phone' => 'telefone', 'address' => 'endereço'] as $field => $label) {
            foreach (['array' => ['invalid'], 'number' => 123, 'boolean' => true] as $type => $value) {
                $cases[$field.' '.$type] = [
                    array_replace(['name' => 'Cliente'], [$field => $value]),
                    $field,
                    'O campo '.$label.' deve ser uma string.',
                ];
            }
        }

        foreach (['name' => 'nome', 'document' => 'CPF/CNPJ', 'phone' => 'telefone'] as $field => $label) {
            $cases[$field.' exceeds 255 characters'] = [
                array_replace(['name' => 'Cliente'], [$field => str_repeat('á', 256)]),
                $field,
                'O campo '.$label.' não pode ser superior a 255 caracteres.',
            ];
        }

        $cases['email exceeds 255 characters'] = [
            ['name' => 'Cliente', 'email' => str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 63)],
            'email',
            'O campo email não pode ser superior a 255 caracteres.',
        ];

        return $cases;
    }

    public function test_255_character_unicode_names_are_accepted_with_a_valid_document_and_phone(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $clientCount = Client::query()->count();
        $payload = [
            'name' => str_repeat('á', 255),
            'document' => '52998224725',
            'email' => str_repeat('a', 64).'@example.test',
            'phone' => '41999991234',
            'address' => rtrim(str_repeat('Endereço São João, número 42. ', 20)),
        ];

        $this->assertCreatedClient($this->postJson('/api/v1/clients', $payload), $payload);

        $this->assertSame($clientCount + 1, Client::query()->count());
    }

    public function test_unvalidated_fields_cannot_overwrite_a_client_or_set_timestamps_or_create_quotes(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $existingClient = Client::factory()->for($user)->create()->refresh();
        $existingAttributes = $existingClient->getAttributes();
        $clientCount = Client::query()->count();
        $quoteCount = DB::table('quotes')->count();
        $this->freezeTime();

        $response = $this->postJson('/api/v1/clients', [
            'name' => 'Novo cliente',
            'id' => $existingClient->id,
            'created_at' => '2000-01-01T00:00:00+00:00',
            'updated_at' => '2000-01-01T00:00:00+00:00',
            'notes' => 'Campo fora do contrato',
            'quotes' => [['title' => 'Orçamento não solicitado']],
        ]);

        $client = $this->assertCreatedClient($response, ['name' => 'Novo cliente']);

        $this->assertNotSame($existingClient->id, $client->id);
        $this->assertSame(now()->getTimestamp(), $client->created_at->getTimestamp());
        $this->assertSame(now()->getTimestamp(), $client->updated_at->getTimestamp());
        $this->assertSame($existingAttributes, $existingClient->fresh()->getAttributes());
        $this->assertSame($clientCount + 1, Client::query()->count());
        $this->assertSame($quoteCount, DB::table('quotes')->count());
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[DataProvider('nonJsonAcceptHeaders')]
    public function test_unauthenticated_requests_return_json_without_json_accept(array $headers): void
    {
        $clientCount = Client::query()->count();

        $this->post('/api/v1/clients', ['name' => 'Cliente'], $headers)
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeaderMissing('Location')
            ->assertJsonStructure(['message']);

        $this->assertSame($clientCount, Client::query()->count());
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[DataProvider('nonJsonAcceptHeaders')]
    public function test_validation_returns_portuguese_json_without_json_accept(array $headers): void
    {
        Sanctum::actingAs(User::factory()->create());
        $clientCount = Client::query()->count();

        $this->post('/api/v1/clients', [], $headers)
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/json')
            ->assertHeaderMissing('Location')
            ->assertJsonValidationErrors(['name'])
            ->assertJsonPath('errors.name.0', 'O campo nome é obrigatório.');

        $this->assertSame($clientCount, Client::query()->count());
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
     * @param  array{name: string, document?: string|null, email?: string|null, phone?: string|null, address?: string|null}  $payload
     */
    private function assertCreatedClient(TestResponse $response, array $payload): Client
    {
        $response->assertCreated()->assertHeader('Content-Type', 'application/json');
        $this->assertIsInt($response->json('data.id'));
        $client = Client::query()->findOrFail($response->json('data.id'));
        $attributes = array_replace([
            'document' => null,
            'email' => null,
            'phone' => null,
            'address' => null,
        ], $payload);

        $this->assertSame('Cliente cadastrado com sucesso.', __('clients.created'));
        $response->assertExactJson([
            'data' => array_merge(['id' => $client->id], $attributes, [
                'created_at' => $client->created_at->toIso8601String(),
                'updated_at' => $client->updated_at->toIso8601String(),
            ]),
            'message' => 'Cliente cadastrado com sucesso.',
        ]);

        $this->assertDatabaseHas('clients', array_merge(['id' => $client->id], $attributes));

        return $client;
    }
}
