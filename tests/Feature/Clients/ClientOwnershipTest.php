<?php

namespace Tests\Feature\Clients;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Materials\Models\QuoteMaterial;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteVersion;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ClientOwnershipTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Ownership tests require PostgreSQL in the testing environment.');
        }

        $this->beginConfiguredDatabaseTransaction();
    }

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Storage::fake('local');
        Storage::fake('public');
        Storage::fake('s3');
    }

    public function test_creation_uses_authenticated_owner_and_ignores_spoofed_user_id(): void
    {
        $users = User::factory()->count(2)->create();

        foreach ($users as $user) {
            Sanctum::actingAs($user);
            $other = $users->first(fn (User $candidate): bool => ! $candidate->is($user));

            foreach ([[], ['user_id' => $other->id], ['user_id' => null]] as $extra) {
                $response = $this->postJson('/api/v1/clients', ['name' => 'Cliente brasileiro'] + $extra)
                    ->assertCreated();
                $this->assertDatabaseHas('clients', ['id' => $response->json('data.id'), 'user_id' => $user->id]);
            }
        }
    }

    public function test_owner_can_read_update_and_delete_but_cannot_transfer_client(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $client = Client::factory()->create(['user_id' => $owner->id]);
        Sanctum::actingAs($owner);

        $this->getJson('/api/v1/clients/'.$client->id)->assertOk()->assertJsonPath('data.id', $client->id);

        foreach ([$other->id, null] as $userId) {
            $this->patchJson('/api/v1/clients/'.$client->id, ['name' => 'Nome atualizado', 'user_id' => $userId])
                ->assertOk()->assertJsonPath('data.name', 'Nome atualizado');
            $this->assertDatabaseHas('clients', ['id' => $client->id, 'user_id' => $owner->id]);
        }

        $this->deleteJson('/api/v1/clients/'.$client->id)->assertSuccessful();
        $this->assertDatabaseMissing('clients', ['id' => $client->id]);
    }

    #[DataProvider('resourceMethods')]
    public function test_foreign_and_legacy_resources_are_404_and_unchanged(string $method): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $owned = Client::factory()->create(['user_id' => $owner->id])->refresh();
        $foreign = Client::factory()->create(['user_id' => $other->id])->refresh();
        $legacy = Client::factory()->create(['user_id' => null])->refresh();

        foreach ([[$owner, $foreign], [$other, $owned], [$owner, $legacy], [$other, $legacy]] as [$user, $client]) {
            Sanctum::actingAs($user);
            $attributes = $client->getAttributes();
            $this->json($method, '/api/v1/clients/'.$client->id, ['name' => 'Tentativa', 'user_id' => $user->id])
                ->assertNotFound()->assertExactJson(['message' => 'Cliente não encontrado.']);
            $this->assertSame($attributes, $client->fresh()->getAttributes());
        }
    }

    /** @return array<string, array{string}> */
    public static function resourceMethods(): array
    {
        return ['show' => ['GET'], 'update' => ['PATCH'], 'delete' => ['DELETE']];
    }

    public function test_foreign_update_returns_404_before_body_validation(): void
    {
        $client = Client::factory()->create();
        Sanctum::actingAs(User::factory()->create());

        $this->patchJson('/api/v1/clients/'.$client->id, ['email' => 'invalid'])
            ->assertNotFound()->assertJsonMissingPath('errors');
    }

    #[DataProvider('searchQueries')]
    public function test_list_search_pages_and_totals_only_include_owned_clients(?string $search): void
    {
        $users = User::factory()->count(2)->create();
        $ids = [];

        foreach ($users as $user) {
            $ids[$user->id] = [];
            foreach (['Ana Ownership', 'Bruna Ownership', 'Carla Ownership'] as $name) {
                $ids[$user->id][] = Client::factory()->create(['user_id' => $user->id, 'name' => $name])->id;
            }
        }
        Client::factory()->create(['user_id' => null, 'name' => 'Ana Ownership']);

        foreach ($users as $user) {
            Sanctum::actingAs($user);
            $other = $users->first(fn (User $candidate): bool => ! $candidate->is($user));
            $query = ['per_page' => 2, 'user_id' => $other->id];
            if ($search !== null) {
                $query['query'] = $search;
            }
            $first = $this->getJson('/api/v1/clients?'.http_build_query($query))->assertOk()
                ->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 2);
            $this->assertSame(array_slice($ids[$user->id], 0, 2), array_column($first->json('data'), 'id'));
            parse_str(parse_url($first->json('links.next'), PHP_URL_QUERY), $next);
            $second = $this->getJson('/api/v1/clients?'.http_build_query($next))->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 3)->assertJsonPath('meta.current_page', 2);
            $this->assertSame([$ids[$user->id][2]], array_column($second->json('data'), 'id'));
            $this->getJson('/api/v1/clients?'.http_build_query(array_replace($query, ['page' => 3])))
                ->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total', 3);
        }
    }

    /** @return array<string, array{string|null}> */
    public static function searchQueries(): array
    {
        return ['omitted' => [null], 'empty converted to null' => [''], 'matching name' => ['ownership']];
    }

    public function test_search_cannot_leak_foreign_or_legacy_email_and_document_matches(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        Client::factory()->create(['user_id' => $owner->id, 'document' => null, 'email' => null]);
        foreach ([$other->id, null] as $userId) {
            Client::factory()->create(['user_id' => $userId, 'email' => 'ownership-secret@example.test', 'document' => '52998224725']);
        }
        Sanctum::actingAs($owner);

        foreach (['ownership-secret', '52998224725'] as $term) {
            $this->getJson('/api/v1/clients?'.http_build_query(['query' => $term]))
                ->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total', 0);
        }
    }

    public function test_normalized_cpf_can_repeat_between_users_but_not_within_one_account(): void
    {
        foreach (User::factory()->count(2)->create() as $user) {
            Sanctum::actingAs($user);
            $response = $this->postJson('/api/v1/clients', ['name' => 'CPF compartilhado', 'document' => '529.982.247-25'])
                ->assertCreated()->assertJsonPath('data.document', '52998224725');
            $id = $response->json('data.id');
            $this->assertDatabaseHas('clients', ['id' => $id, 'user_id' => $user->id, 'document' => '52998224725']);
            $this->postJson('/api/v1/clients', ['name' => 'Duplicado', 'document' => '52998224725'])
                ->assertUnprocessable()->assertJsonValidationErrors('document');
            $client = Client::factory()->create(['user_id' => $user->id, 'document' => null])->refresh();
            $attributes = $client->getAttributes();
            $this->patchJson('/api/v1/clients/'.$client->id, ['document' => '529.982.247-25'])
                ->assertUnprocessable()->assertJsonValidationErrors('document');
            $this->assertSame($attributes, $client->fresh()->getAttributes());
            $this->patchJson('/api/v1/clients/'.$id, ['document' => '529.982.247-25'])
                ->assertOk()->assertJsonPath('data.document', '52998224725');
        }
    }

    public function test_update_accepts_cpf_used_only_by_another_user_and_legacy_client(): void
    {
        $owner = User::factory()->create();
        Client::factory()->create(['document' => '52998224725']);
        Client::factory()->create(['user_id' => null, 'document' => '52998224725']);
        $client = Client::factory()->create(['user_id' => $owner->id, 'document' => null]);
        Sanctum::actingAs($owner);

        $this->patchJson('/api/v1/clients/'.$client->id, ['document' => '529.982.247-25'])
            ->assertOk()->assertJsonPath('data.document', '52998224725');
        $this->assertDatabaseHas('clients', ['id' => $client->id, 'user_id' => $owner->id, 'document' => '52998224725']);
    }

    public function test_account_without_clients_has_zero_total_even_when_foreign_and_legacy_exist(): void
    {
        Client::factory()->create();
        Client::factory()->create(['user_id' => null]);
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/clients?query=')->assertOk()
            ->assertJsonPath('data', [])->assertJsonPath('meta.total', 0)->assertJsonPath('links.next', null);
    }

    public function test_factory_relationships_and_owned_scope_preserve_nullable_legacy_owner(): void
    {
        $client = Client::factory()->create();
        $this->assertInstanceOf(User::class, $client->user);
        $this->assertSame($client->user_id, $client->user->id);
        $other = Client::factory()->create();
        $legacy = Client::factory()->create(['user_id' => null]);

        $this->assertTrue($client->user->clients->contains($client));
        $this->assertFalse($client->user->clients->contains($other));
        $this->assertFalse($client->user->clients->contains($legacy));
        $this->assertSame([$client->id], Client::query()->ownedBy($client->user->id)->pluck('id')->all());
        $this->assertSame([$other->id], Client::query()->ownedBy($other->user_id)->pluck('id')->all());
        $this->assertNull($legacy->user);
        $this->assertDatabaseHas('clients', ['id' => $legacy->id, 'user_id' => null]);
    }

    public function test_database_rejects_duplicate_documents_for_the_same_professional(): void
    {
        $client = Client::factory()->create();
        $this->expectException(UniqueConstraintViolationException::class);
        DB::transaction(fn () => Client::factory()->for($client->user)->create(['document' => $client->document]));
    }

    public function test_foreign_quote_and_material_endpoints_are_inaccessible_without_side_effects(): void
    {
        Queue::fake();
        $version = QuoteVersion::factory()->create();
        $material = QuoteMaterial::factory()->for($version->quote)->create();
        $quantity = $material->quantity;
        Sanctum::actingAs(User::factory()->create());
        $quotePath = '/api/v1/quotes/'.$version->quote_id;
        $materialPath = $quotePath.'/materials';
        $missing = $this->getJson('/api/v1/quotes/9223372036854775807')->assertNotFound()->json();

        foreach ([$quotePath, $quotePath.'/pdf', $materialPath, $materialPath.'/'.$material->id, $materialPath.'/pdf'] as $path) {
            $this->getJson($path)->assertNotFound()->assertExactJson($missing);
        }
        $this->patchJson($quotePath, ['description' => []])->assertNotFound();
        $this->deleteJson($quotePath)->assertNotFound();
        $this->postJson($quotePath.'/send', ['send_whatsapp' => true])->assertNotFound();
        $this->postJson($materialPath, ['name' => 'Tinta', 'quantity' => 1])->assertNotFound();
        $this->patchJson($materialPath.'/'.$material->id, ['quantity' => 3])->assertNotFound();
        $this->deleteJson($materialPath.'/'.$material->id)->assertNotFound();
        $this->postJson('/api/v1/quotes', [
            'client_id' => $version->quote->client_id, 'service_address' => 'Rua de teste',
            'description' => 'Serviço', 'total_cents' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('client_id');
        $this->assertSame('draft', $version->fresh()->status);
        $this->assertSame($quantity, $material->fresh()->quantity);
        Queue::assertNothingPushed();
        Http::assertNothingSent();
        Storage::disk('s3')->assertEmpty();
    }

    public function test_quote_search_excludes_foreign_and_unowned_quotes_including_total_counts(): void
    {
        $owner = User::factory()->create();
        $owned = Quote::factory()->for(Client::factory()->for($owner))->create(['number' => 'ISOLAMENTO-JOAO-1']);
        Quote::factory()->create(['number' => 'ISOLAMENTO-JOAO-2']);
        Quote::factory()->for(Client::factory()->state(['user_id' => null]))->create(['number' => 'ISOLAMENTO-JOAO-3']);
        Sanctum::actingAs($owner);

        foreach (['', '?query=ISOLAMENTO-JOAO'] as $query) {
            $this->getJson('/api/v1/quotes'.$query)->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $owned->id)->assertJsonPath('meta.total', 1);
        }
    }

    public function test_signed_public_links_still_work_for_a_different_authenticated_professional(): void
    {
        $version = QuoteVersion::factory()->create(['status' => 'sent', 'sent_at' => now()]);
        QuoteMaterial::factory()->for($version->quote)->create();
        Sanctum::actingAs(User::factory()->create());
        $parameters = ['quote' => $version->quote_id, 'version' => $version->id];

        $this->getJson(URL::temporarySignedRoute('quotes.approval', now()->addHour(), $parameters))->assertOk();
        $this->get(URL::temporarySignedRoute('quotes.shared-pdf', now()->addHour(), $parameters))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get(URL::temporarySignedRoute('quotes.materials.shared-pdf', now()->addHour(), $parameters))
            ->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->postJson(URL::temporarySignedRoute('quotes.decision', now()->addHour(), $parameters), ['decision' => 'approved'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
        Http::assertNothingSent();
    }

    public function test_schema_links_clients_to_users_and_enforces_document_uniqueness_per_owner(): void
    {
        $index = collect(Schema::getIndexes('clients'))->firstWhere('name', 'clients_user_id_document_unique');
        $foreignKey = collect(Schema::getForeignKeys('clients'))->firstWhere('name', 'clients_user_id_foreign');

        $this->assertSame(['user_id', 'document'], $index['columns']);
        $this->assertTrue($index['unique']);
        $this->assertSame(['user_id'], $foreignKey['columns']);
        $this->assertSame('users', $foreignKey['foreign_table']);
        $this->assertSame('restrict', $foreignKey['on_delete']);
    }
}
