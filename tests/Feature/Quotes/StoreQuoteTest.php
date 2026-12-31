<?php

declare(strict_types=1);

namespace Tests\Feature\Quotes;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteItem;
use App\Modules\Quotes\Models\QuoteVersion;
use App\Modules\Quotes\Repositories\Contracts\QuoteRepositoryContract;
use App\Modules\Quotes\Repositories\QuoteRepository;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class StoreQuoteTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing')
            || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Quote tests require the configured PostgreSQL connection in the testing environment.');
        }

        $this->beginConfiguredDatabaseTransaction();
    }

    public function test_a_real_token_creates_a_draft_with_snapshot_and_ordered_items(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('store-quote');
        $client = Client::factory()->for($user)->create()->refresh();
        $clientAttributes = $client->getAttributes();
        $quoteCount = Quote::query()->count();
        $versionCount = QuoteVersion::query()->count();
        $itemCount = QuoteItem::query()->count();

        $response = $this->postJson('/api/v1/quotes', $this->payload($client) + [
            'payment_terms' => 'Entrada de 50% e saldo na conclusão.',
            'items' => [['description' => 'Preparar as paredes'], ['description' => 'Aplicar acabamento']],
        ], ['Authorization' => 'Bearer '.$token->plainTextToken]);

        $response->assertCreated()
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonPath('message', 'Orçamento cadastrado com sucesso.')
            ->assertJsonPath('data.client_id', $client->id)
            ->assertJsonPath('data.work_status', 'open')
            ->assertJsonPath('data.approved_version_id', null)
            ->assertJsonPath('data.completed_at', null)
            ->assertJsonCount(1, 'data.versions')
            ->assertJsonPath('data.versions.0.version_number', 1)
            ->assertJsonPath('data.versions.0.status', 'draft')
            ->assertJsonPath('data.versions.0.total_cents', 150000)
            ->assertJsonPath('data.versions.0.payment_terms', 'Entrada de 50% e saldo na conclusão.')
            ->assertJsonPath('data.versions.0.items.0.description', 'Preparar as paredes')
            ->assertJsonPath('data.versions.0.items.0.position', 0)
            ->assertJsonPath('data.versions.0.items.1.description', 'Aplicar acabamento')
            ->assertJsonPath('data.versions.0.items.1.position', 1)
            ->assertJsonMissingPath('data.versions.0.approval_token_hash');

        $quote = Quote::query()->findOrFail($response->json('data.id'));
        $version = $quote->versions()->sole();
        $this->assertMatchesRegularExpression('/\AQUO-[0-9A-HJKMNP-TV-Z]{26}\z/', $quote->number);
        $expectedSnapshot = $client->only(['name', 'document', 'email', 'phone', 'address']);
        $storedSnapshot = $version->client_snapshot;
        ksort($expectedSnapshot);
        ksort($storedSnapshot);
        $this->assertSame($expectedSnapshot, $storedSnapshot);
        $this->assertNull($version->approval_token_hash);
        $this->assertNull($version->sent_at);
        $this->assertNull($version->approved_at);
        $this->assertSame($quoteCount + 1, Quote::query()->count());
        $this->assertSame($versionCount + 1, QuoteVersion::query()->count());
        $this->assertSame($itemCount + 2, QuoteItem::query()->count());
        $this->assertSame($clientAttributes, $client->fresh()->getAttributes());

        $client->update(['name' => 'Nome alterado depois do orçamento']);
        $this->assertSame($clientAttributes['name'], $version->fresh()->client_snapshot['name']);
    }

    public function test_minimal_creation_preserves_null_snapshot_fields_and_generates_distinct_numbers(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create(['document' => null, 'email' => null, 'phone' => null, 'address' => null]);
        $first = $this->postJson('/api/v1/quotes', $this->payload($client))
            ->assertCreated()
            ->assertJsonPath('data.versions.0.payment_terms', null)
            ->assertJsonPath('data.versions.0.items', [])
            ->assertJsonPath('data.versions.0.client_snapshot.document', null);
        $second = $this->postJson('/api/v1/quotes', array_replace($this->payload($client), [
            'total_cents' => 0, 'items' => [], 'payment_terms' => '',
        ]))->assertCreated()->assertJsonPath('data.versions.0.total_cents', 0)
            ->assertJsonPath('data.versions.0.payment_terms', null)
            ->assertJsonPath('data.versions.0.items', []);

        $this->assertNotSame($first->json('data.number'), $second->json('data.number'));
    }

    public function test_client_cannot_control_internal_fields(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create();
        $existingQuote = Quote::factory()->create()->refresh();
        $existingAttributes = $existingQuote->getAttributes();

        $response = $this->postJson('/api/v1/quotes', $this->payload($client) + [
            'id' => $existingQuote->id,
            'number' => 'FORGED', 'work_status' => 'completed', 'approved_version_id' => 1,
            'completed_at' => now()->toIso8601String(), 'version_number' => 99, 'status' => 'approved',
            'client_snapshot' => ['name' => 'FORGED'], 'approval_token_hash' => 'FORGED',
            'sent_at' => now()->toIso8601String(), 'approved_at' => now()->toIso8601String(),
            'client_feedback' => 'FORGED', 'created_at' => '2000-01-01T00:00:00+00:00',
        ])->assertCreated()
            ->assertJsonPath('data.work_status', 'open')
            ->assertJsonPath('data.approved_version_id', null)
            ->assertJsonPath('data.completed_at', null)
            ->assertJsonPath('data.versions.0.version_number', 1)
            ->assertJsonPath('data.versions.0.status', 'draft')
            ->assertJsonPath('data.versions.0.client_snapshot.name', $client->name);

        $quote = Quote::query()->findOrFail($response->json('data.id'));
        $version = $quote->versions()->sole();
        $this->assertNotSame($existingQuote->id, $quote->id);
        $this->assertMatchesRegularExpression('/\AQUO-[0-9A-HJKMNP-TV-Z]{26}\z/', $quote->number);
        $this->assertNull($version->approval_token_hash);
        $this->assertNull($version->sent_at);
        $this->assertNull($version->approved_at);
        $this->assertNull($version->client_feedback);
        $this->assertNotSame(2000, $quote->created_at->year);
        $this->assertNotSame(2000, $version->created_at->year);
        $this->assertSame($existingAttributes, $existingQuote->fresh()->getAttributes());
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('invalidPayloads')]
    public function test_invalid_input_does_not_persist_any_part_of_the_quote(array $changes, string $field): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create();
        $counts = [Quote::query()->count(), QuoteVersion::query()->count(), QuoteItem::query()->count()];

        $this->postJson('/api/v1/quotes', array_replace($this->payload($client), $changes))
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field)
            ->assertJsonMissingPath('data');

        $this->assertSame($counts, [Quote::query()->count(), QuoteVersion::query()->count(), QuoteItem::query()->count()]);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidPayloads(): array
    {
        return [
            'null client' => [['client_id' => null], 'client_id'],
            'text client' => [['client_id' => 'abc'], 'client_id'],
            'zero client' => [['client_id' => 0], 'client_id'],
            'out of range client' => [['client_id' => '9223372036854775808'], 'client_id'],
            'empty address' => [['service_address' => '   '], 'service_address'],
            'array address' => [['service_address' => []], 'service_address'],
            'empty description' => [['description' => ''], 'description'],
            'array description' => [['description' => []], 'description'],
            'null total' => [['total_cents' => null], 'total_cents'],
            'negative total' => [['total_cents' => -1], 'total_cents'],
            'decimal total' => [['total_cents' => 1.5], 'total_cents'],
            'text total' => [['total_cents' => 'abc'], 'total_cents'],
            'out of range total' => [['total_cents' => '9223372036854775808'], 'total_cents'],
            'array payment terms' => [['payment_terms' => []], 'payment_terms'],
            'null items' => [['items' => null], 'items'],
            'text items' => [['items' => 'service'], 'items'],
            'associative items' => [['items' => ['one' => ['description' => 'Service']]], 'items'],
            'empty item' => [['items' => [[]]], 'items.0.description'],
            'invalid item description' => [['items' => [['description' => '   ']]], 'items.0.description'],
            'protected item parent' => [['items' => [['description' => 'Service', 'quote_version_id' => 1]]], 'items.0'],
            'protected item order' => [['items' => [['description' => 'Service', 'position' => 10]]], 'items.0'],
        ];
    }

    public function test_missing_required_fields_and_unknown_clients_return_portuguese_validation_errors(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/quotes', [])->assertUnprocessable()
            ->assertJsonValidationErrors(['client_id', 'service_address', 'description', 'total_cents'])
            ->assertJsonPath('errors.client_id.0', 'O campo cliente é obrigatório.');

        $client = Client::factory()->make();
        $this->postJson('/api/v1/quotes', array_replace($this->payload($client), [
            'client_id' => (int) Client::query()->max('id') + 1,
        ]))->assertUnprocessable()->assertJsonValidationErrors('client_id');
    }

    public function test_authentication_is_required_before_validation(): void
    {
        $counts = [Quote::query()->count(), QuoteVersion::query()->count(), QuoteItem::query()->count()];
        $this->postJson('/api/v1/quotes', [])->assertUnauthorized();
        $this->postJson('/api/v1/quotes', [], ['Authorization' => 'Bearer invalid-token'])->assertUnauthorized();
        $this->assertSame($counts, [Quote::query()->count(), QuoteVersion::query()->count(), QuoteItem::query()->count()]);
    }

    public function test_a_failure_after_persistence_rolls_back_the_entire_quote(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $client = Client::factory()->for($user)->create();
        $counts = [Quote::query()->count(), QuoteVersion::query()->count(), QuoteItem::query()->count()];
        $transactionLevel = DB::transactionLevel();
        $repository = Mockery::mock(QuoteRepositoryContract::class);
        $repository->shouldReceive('create')->once()->andReturnUsing(function (array $data, array $versionData, array $items): never {
            (new QuoteRepository)->create($data, $versionData, $items);

            throw new RuntimeException('Simulated quote creation failure.');
        });
        $this->instance(QuoteRepositoryContract::class, $repository);
        $this->withoutExceptionHandling();

        try {
            $this->postJson('/api/v1/quotes', $this->payload($client) + ['items' => [['description' => 'Service']]]);
            $this->fail('The simulated failure must propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated quote creation failure.', $exception->getMessage());
        }

        $this->assertSame($transactionLevel, DB::transactionLevel());
        $this->assertSame($counts, [Quote::query()->count(), QuoteVersion::query()->count(), QuoteItem::query()->count()]);
        $this->assertDatabaseHas('clients', ['id' => $client->id]);
    }

    /** @return array{client_id: int|null, service_address: string, description: string, total_cents: int} */
    private function payload(Client $client): array
    {
        return [
            'client_id' => $client->id,
            'service_address' => 'Rua das Flores, 123, Curitiba - PR',
            'description' => 'Preparação e pintura das paredes.',
            'total_cents' => 150000,
        ];
    }
}
