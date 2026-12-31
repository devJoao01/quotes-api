<?php

declare(strict_types=1);

namespace Tests\Feature\Clients;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ClientDocumentTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Document tests require the configured PostgreSQL connection in the testing environment.');
        }

        $this->beginConfiguredDatabaseTransaction();
    }

    #[DataProvider('validDocuments')]
    public function test_create_normalizes_and_persists_valid_documents(string $input, string $normalized): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->postJson('/api/v1/clients', ['name' => 'Documento válido', 'document' => $input])
            ->assertCreated()
            ->assertJsonPath('data.document', $normalized);

        $this->assertDatabaseHas('clients', ['id' => $response->json('data.id'), 'document' => $normalized]);
    }

    #[DataProvider('validDocuments')]
    public function test_update_normalizes_and_persists_valid_documents(string $input, string $normalized): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create(['document' => null]);

        $this->patchJson('/api/v1/clients/'.$client->id, ['document' => $input])
            ->assertOk()
            ->assertJsonPath('data.document', $normalized);

        $this->assertSame($normalized, $client->fresh()->document);
    }

    /** @return array<string, array{string, string}> */
    public static function validDocuments(): array
    {
        return [
            'masked CPF' => ['529.982.247-25', '52998224725'],
            'compact CPF' => ['52998224725', '52998224725'],
            'leading zero CPF' => ['012.345.678-90', '01234567890'],
            'masked numeric CNPJ' => ['11.222.333/0001-81', '11222333000181'],
            'compact numeric CNPJ' => ['11222333000181', '11222333000181'],
            'masked alphanumeric CNPJ' => ['12.ABC.345/01DE-35', '12ABC34501DE35'],
            'lowercase compact CNPJ' => ['12abc34501de35', '12ABC34501DE35'],
            'padded lowercase masked CNPJ' => [' 12.abc.345/01de-35 ', '12ABC34501DE35'],
        ];
    }

    #[DataProvider('invalidDocuments')]
    public function test_invalid_documents_are_rejected_without_inserts_or_updates(mixed $document): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create()->refresh();
        $attributes = $client->getAttributes();
        $count = Client::query()->count();

        $this->postJson('/api/v1/clients', ['name' => 'Não criar', 'document' => $document])
            ->assertUnprocessable()->assertJsonValidationErrors('document');
        $this->patchJson('/api/v1/clients/'.$client->id, ['name' => 'Não alterar', 'document' => $document])
            ->assertUnprocessable()->assertJsonValidationErrors('document');

        $this->assertSame($count, Client::query()->count());
        $this->assertSame($attributes, $client->fresh()->getAttributes());
    }

    /** @return array<string, array{mixed}> */
    public static function invalidDocuments(): array
    {
        return [
            'CPF checksum' => ['52998224724'],
            'numeric CNPJ checksum' => ['11222333000180'],
            'alphanumeric CNPJ checksum' => ['12ABC34501DE36'],
            'repeated CPF' => ['11111111111'],
            'repeated CNPJ' => ['00000000000000'],
            'CPF with letters bypass' => ['ABC52998224725'],
            'CPF with symbol' => ['52998224725!'],
            'CNPJ with symbol' => ['12ABC34501DE35!'],
            'wrong CPF mask' => ['529-982-247-25'],
            'wrong CNPJ mask' => ['12-ABC-345-01DE-35'],
            'interior spaces' => ['529 982 24725'],
            'unicode' => ['１２ABC34501DE35'],
            'letter check digits' => ['12ABC34501DEAB'],
            'short' => ['123'],
            'overlong' => [str_repeat('9', 256)],
            'number' => [52998224725],
            'array' => [['52998224725']],
            'boolean' => [true],
        ];
    }

    public function test_checksum_errors_use_the_library_portuguese_messages(): void
    {
        Sanctum::actingAs(User::factory()->create());

        foreach (['52998224724' => 'CPF', '12ABC34501DE36' => 'CNPJ'] as $document => $type) {
            $this->postJson('/api/v1/clients', ['name' => 'Inválido', 'document' => (string) $document])
                ->assertUnprocessable()
                ->assertJsonPath('errors.document.0', 'O campo CPF/CNPJ não é um '.$type.' válido.');
        }
    }

    #[DataProvider('equivalentDocuments')]
    public function test_uniqueness_compares_canonical_documents_on_create_and_update(string $stored, string $input): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $existing = Client::factory()->for($user)->create(['document' => $stored])->refresh();
        $other = Client::factory()->for($user)->create()->refresh();
        $original = $existing->getAttributes();
        $otherOriginal = $other->getAttributes();
        $count = Client::query()->count();

        $this->postJson('/api/v1/clients', ['name' => 'Duplicado', 'document' => $input])
            ->assertUnprocessable()
            ->assertJsonPath('errors.document.0', 'O campo CPF/CNPJ já está sendo utilizado.');
        $this->patchJson('/api/v1/clients/'.$other->id, ['document' => $input])
            ->assertUnprocessable()
            ->assertJsonPath('errors.document.0', 'O campo CPF/CNPJ já está sendo utilizado.');

        $this->assertSame($count, Client::query()->count());
        $this->assertSame($otherOriginal, $other->fresh()->getAttributes());
        $this->assertSame($original, $existing->fresh()->getAttributes());

        $this->patchJson('/api/v1/clients/'.$existing->id, ['document' => $input])
            ->assertOk()->assertJsonPath('data.document', $stored);
    }

    /** @return array<string, array{string, string}> */
    public static function equivalentDocuments(): array
    {
        return [
            'CPF' => ['52998224725', '529.982.247-25'],
            'numeric CNPJ' => ['11222333000181', '11.222.333/0001-81'],
            'alphanumeric CNPJ' => ['12ABC34501DE35', '12.abc.345/01de-35'],
        ];
    }

    public function test_patch_without_document_preserves_legacy_value_and_null_can_clear_it(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create(['document' => 'legacy-invalid-document']);

        $this->patchJson('/api/v1/clients/'.$client->id, ['name' => 'Atualizado'])
            ->assertOk()->assertJsonPath('data.document', 'legacy-invalid-document');
        $this->assertSame('legacy-invalid-document', $client->fresh()->document);
        $this->patchJson('/api/v1/clients/'.$client->id, ['document' => null])
            ->assertOk()->assertJsonPath('data.document', null);
    }
}
