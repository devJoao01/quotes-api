<?php

declare(strict_types=1);

namespace Tests\Feature\Clients;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Quotes\Models\Quote;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

class UpdateClientTest extends TestCase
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

    public function test_a_real_token_can_update_all_fields_without_changing_other_clients_or_quotes(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('update-client');
        $client = Client::factory()->for($user)->create()->refresh();
        $otherClient = Client::factory()->for($user)->create()->refresh();
        $quote = Quote::factory()->for($client)->create()->refresh();
        $otherAttributes = $otherClient->getAttributes();
        $quoteAttributes = $quote->getAttributes();
        $clientCount = Client::query()->count();
        $createdAt = $client->created_at->toIso8601String();
        $oldUpdatedAt = $client->updated_at->toIso8601String();
        $this->travel(1)->minutes();
        $payload = [
            'name' => 'João da Conceição Atualizado',
            'document' => '11.222.333/0001-81',
            'email' => 'joao.atualizado@example.test',
            'phone' => '+55 (11) 99999-9876',
            'address' => "Rua São José, 456\nSão Paulo — SP",
        ];

        $response = $this->patchJson('/api/v1/clients/'.$client->id, $payload, [
            'Authorization' => 'Bearer '.$token->plainTextToken,
        ]);

        $this->assertUpdatedClient($response, $client, array_replace($payload, ['document' => '11222333000181', 'phone' => '11999999876']));
        $this->assertSame($createdAt, $client->created_at->toIso8601String());
        $this->assertNotSame($oldUpdatedAt, $client->updated_at->toIso8601String());
        $this->assertSame($clientCount, Client::query()->count());
        $this->assertSame($otherAttributes, $otherClient->fresh()->getAttributes());
        $this->assertSame($quoteAttributes, $quote->fresh()->getAttributes());
        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->accessToken->id]);
    }

    #[DataProvider('partialUpdates')]
    public function test_only_the_submitted_field_changes(string $field, string $value): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create()->refresh();
        $expected = array_replace($client->only(['name', 'document', 'email', 'phone', 'address']), [$field => $value]);

        $this->assertUpdatedClient(
            $this->patchJson('/api/v1/clients/'.$client->id, [$field => $value]),
            $client,
            $expected,
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function partialUpdates(): array
    {
        return [
            'name' => ['name', 'Novo nome'],
            'document' => ['document', '52998224725'],
            'email' => ['email', 'novo@example.test'],
            'phone' => ['phone', '41999991234'],
            'address' => ['address', 'Novo endereço'],
        ];
    }

    #[DataProvider('emptyOptionalValues')]
    public function test_optional_fields_can_be_cleared_without_changing_name(?string $value): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create()->refresh();
        $payload = array_fill_keys(['document', 'email', 'phone', 'address'], $value);
        $expected = array_fill_keys(['document', 'email', 'phone', 'address'], null);
        $expected['name'] = $client->name;

        $this->assertUpdatedClient($this->patchJson('/api/v1/clients/'.$client->id, $payload), $client, $expected);
    }

    /**
     * @return array<string, array{string|null}>
     */
    public static function emptyOptionalValues(): array
    {
        return ['null' => [null], 'empty string' => [''], 'whitespace' => ['   ']];
    }

    public function test_a_client_can_keep_its_own_document_and_change_another_field(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create()->refresh();
        $expected = array_replace($client->only(['name', 'document', 'email', 'phone', 'address']), ['name' => 'Nome atualizado']);

        $this->assertUpdatedClient(
            $this->patchJson('/api/v1/clients/'.$client->id, ['name' => $expected['name'], 'document' => $client->document]),
            $client,
            $expected,
        );
    }

    public function test_a_duplicate_document_returns_422_without_changing_clients(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->withoutExceptionHandling([ValidationException::class]);
        $client = Client::factory()->for($user)->create()->refresh();
        $otherClient = Client::factory()->for($user)->create()->refresh();
        $attributes = $client->getAttributes();
        $otherAttributes = $otherClient->getAttributes();
        $clientCount = Client::query()->count();

        $this->patchJson('/api/v1/clients/'.$client->id, [
            'name' => 'Não deve persistir',
            'document' => $otherClient->document,
        ])
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/json')
            ->assertExactJson([
                'message' => 'O campo CPF/CNPJ já está sendo utilizado.',
                'errors' => ['document' => ['O campo CPF/CNPJ já está sendo utilizado.']],
            ]);

        $this->assertSame($attributes, $client->fresh()->getAttributes());
        $this->assertSame($otherAttributes, $otherClient->fresh()->getAttributes());
        $this->assertSame($clientCount, Client::query()->count());
    }

    public function test_a_body_id_cannot_bypass_document_uniqueness_for_the_route_client(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create()->refresh();
        $otherClient = Client::factory()->for($user)->create()->refresh();
        $attributes = $client->getAttributes();
        $otherAttributes = $otherClient->getAttributes();

        $this->patchJson('/api/v1/clients/'.$client->id, [
            'id' => $otherClient->id,
            'document' => $otherClient->document,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['document']);

        $this->assertSame($attributes, $client->fresh()->getAttributes());
        $this->assertSame($otherAttributes, $otherClient->fresh()->getAttributes());
    }

    public function test_more_than_one_client_can_have_a_null_document(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        Client::factory()->for($user)->create(['document' => null]);
        $client = Client::factory()->for($user)->create()->refresh();
        $expected = array_replace($client->only(['name', 'document', 'email', 'phone', 'address']), ['document' => null]);

        $this->assertUpdatedClient($this->patchJson('/api/v1/clients/'.$client->id, ['document' => null]), $client, $expected);
    }

    public function test_empty_payload_is_a_no_op_and_protected_fields_are_ignored(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create()->refresh();
        $otherClient = Client::factory()->for($user)->create()->refresh();
        $attributes = $client->getAttributes();
        $otherAttributes = $otherClient->getAttributes();
        $quoteCount = Quote::query()->count();
        $expected = $client->only(['name', 'document', 'email', 'phone', 'address']);
        $this->travel(1)->minutes();

        foreach ([[], [
            'id' => $otherClient->id,
            'created_at' => '2000-01-01T00:00:00+00:00',
            'updated_at' => '2000-01-01T00:00:00+00:00',
            'notes' => 'Campo fora do contrato',
            'quotes' => [['number' => 'Não criar']],
        ]] as $payload) {
            $this->assertUpdatedClient($this->patchJson('/api/v1/clients/'.$client->id, $payload), $client, $expected);
            $this->assertSame($attributes, $client->fresh()->getAttributes());
        }

        $this->assertSame($otherAttributes, $otherClient->fresh()->getAttributes());
        $this->assertSame($quoteCount, Quote::query()->count());
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('invalidPayloads')]
    public function test_invalid_fields_return_portuguese_errors_without_changing_the_client(array $payload, string $field, string $message): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create()->refresh();
        $attributes = $client->getAttributes();

        $response = $this->patchJson('/api/v1/clients/'.$client->id, $payload)
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonValidationErrors([$field]);

        $this->assertContains($message, $response->json('errors.'.$field));
        $this->assertSame($attributes, $client->fresh()->getAttributes());
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidPayloads(): array
    {
        $cases = [
            'null name' => [['name' => null], 'name', 'O campo nome é obrigatório.'],
            'empty name' => [['name' => ''], 'name', 'O campo nome é obrigatório.'],
            'whitespace name' => [['name' => '   '], 'name', 'O campo nome é obrigatório.'],
            'invalid email' => [['email' => 'invalid-email'], 'email', 'O campo email deve ser um endereço de e-mail válido.'],
        ];

        foreach (['name' => 'nome', 'document' => 'CPF/CNPJ', 'email' => 'email', 'phone' => 'telefone', 'address' => 'endereço'] as $field => $label) {
            foreach (['array' => ['invalid'], 'number' => 123, 'boolean' => true] as $type => $value) {
                $cases[$field.' '.$type] = [[$field => $value], $field, 'O campo '.$label.' deve ser uma string.'];
            }
        }

        foreach (['name' => 'nome', 'document' => 'CPF/CNPJ', 'phone' => 'telefone'] as $field => $label) {
            $cases[$field.' too long'] = [[$field => str_repeat('á', 256)], $field, 'O campo '.$label.' não pode ser superior a 255 caracteres.'];
        }

        $cases['email too long'] = [
            ['email' => str_repeat('a', 64).'@'.str_repeat('b', 63).'.'.str_repeat('c', 63).'.'.str_repeat('d', 63)],
            'email',
            'O campo email não pode ser superior a 255 caracteres.',
        ];

        return $cases;
    }

    public function test_255_character_unicode_names_are_accepted_with_a_valid_document_and_phone(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create()->refresh();
        $payload = [
            'name' => str_repeat('á', 255),
            'document' => '52998224725',
            'email' => 'unicode@example.test',
            'phone' => '41999991234',
            'address' => rtrim(str_repeat('Endereço São José. ', 20)),
        ];

        $this->assertUpdatedClient($this->patchJson('/api/v1/clients/'.$client->id, $payload), $client, $payload);
    }

    public function test_a_missing_client_returns_404_without_creating_a_record(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $missingId = ((int) Client::query()->max('id')) + 1;
        $clientCount = Client::query()->count();

        $this->patchJson('/api/v1/clients/'.$missingId, ['name' => 'Não criar'])
            ->assertNotFound()
            ->assertExactJson(['message' => 'Cliente não encontrado.']);

        $this->assertSame($clientCount, Client::query()->count());
    }

    public function test_a_zero_padded_existing_id_resolves_the_client_with_native_binding(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create()->refresh();
        $expected = array_replace($client->only(['name', 'document', 'email', 'phone', 'address']), ['name' => 'Nome atualizado']);

        $this->assertUpdatedClient(
            $this->patchJson('/api/v1/clients/0'.$client->id, ['name' => $expected['name'], 'document' => $client->document]),
            $client,
            $expected,
        );
    }

    #[DataProvider('invalidIdentifiers')]
    public function test_invalid_identifiers_return_404_instead_of_server_errors(string $id): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->patchJson('/api/v1/clients/'.$id, ['name' => 'Não atualizar'])
            ->assertNotFound()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonMissingPath('data');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidIdentifiers(): array
    {
        return ['zero' => ['0'], 'negative' => ['-1'], 'text' => ['invalid'], 'overflow' => ['9223372036854775808']];
    }

    #[DataProvider('invalidAuthenticationStates')]
    public function test_invalid_authentication_cannot_update_clients(string $state): void
    {
        $client = Client::factory()->create()->refresh();
        $attributes = $client->getAttributes();
        $headers = [];

        if ($state !== 'missing') {
            $token = User::factory()->create()->createToken('update-client', ['*'], $state === 'expired' ? now()->subMinute() : null);

            if ($state === 'revoked') {
                $token->accessToken->delete();
            }

            $headers['Authorization'] = 'Bearer '.$token->plainTextToken.($state === 'tampered' ? 'tampered' : '');
        }

        $this->patchJson('/api/v1/clients/'.$client->id, ['name' => 'Não autorizado'], $headers)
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
    public function test_success_and_validation_responses_are_json_without_json_accept(array $headers): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create()->refresh();
        $expected = array_replace($client->only(['name', 'document', 'email', 'phone', 'address']), ['name' => 'Atualizado']);

        $this->assertUpdatedClient($this->patch('/api/v1/clients/'.$client->id, ['name' => 'Atualizado'], $headers), $client, $expected);

        $this->patch('/api/v1/clients/'.$client->id, ['email' => 'invalid-email'], $headers)
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonValidationErrors(['email']);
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
     * @param  array{name: string, document: string|null, email: string|null, phone: string|null, address: string|null}  $expected
     */
    private function assertUpdatedClient(TestResponse $response, Client $client, array $expected): void
    {
        $response->assertOk()->assertHeader('Content-Type', 'application/json');
        $client->refresh();

        $response->assertExactJson([
            'data' => array_merge(['id' => $client->id], $expected, [
                'created_at' => $client->created_at->toIso8601String(),
                'updated_at' => $client->updated_at->toIso8601String(),
            ]),
            'message' => 'Cliente atualizado com sucesso.',
        ]);

        $this->assertDatabaseHas('clients', array_merge(['id' => $client->id], $expected));
    }
}
