<?php

declare(strict_types=1);

namespace Tests\Feature\Quotes;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Fiscal\Models\FiscalInvoice;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteCancellation;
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

class UpdateQuoteTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Quote tests require PostgreSQL in the testing environment.');
        }

        $this->beginConfiguredDatabaseTransaction();
    }

    public function test_a_real_token_updates_the_draft_without_rewriting_history_or_identity(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('update-quote');
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();
        $history = QuoteVersion::factory()->for($quote)->sent()->create()->refresh();
        $version = QuoteVersion::factory()->for($quote)->create(['version_number' => 2])->refresh();
        $item = QuoteItem::factory()->for($version)->create();
        $historyAttributes = $history->getAttributes();
        $snapshot = $version->client_snapshot;

        $this->patchJson('/api/v1/quotes/'.$quote->id, [
            'description' => 'Serviço revisado', 'service_address' => 'Rua nova, 12',
            'total_cents' => 200000, 'payment_terms' => null,
            'items' => [['description' => 'Preparação'], ['description' => 'Execução']],
            'client_id' => 999, 'number' => 'CHANGED', 'status' => 'approved',
            'client_snapshot' => ['name' => 'Changed'],
        ], ['Authorization' => 'Bearer '.$token->plainTextToken])
            ->assertOk()->assertJsonPath('message', __('quotes.updated'))
            ->assertJsonPath('data.client_id', $quote->client_id)
            ->assertJsonPath('data.number', $quote->number)
            ->assertJsonCount(2, 'data.versions')
            ->assertJsonPath('data.versions.1.id', $version->id)
            ->assertJsonPath('data.versions.1.status', 'draft')
            ->assertJsonPath('data.versions.1.description', 'Serviço revisado')
            ->assertJsonPath('data.versions.1.service_address', 'Rua nova, 12')
            ->assertJsonPath('data.versions.1.total_cents', 200000)
            ->assertJsonPath('data.versions.1.payment_terms', null)
            ->assertJsonPath('data.versions.1.client_snapshot', $snapshot)
            ->assertJsonPath('data.versions.1.items.0.position', 0)
            ->assertJsonPath('data.versions.1.items.1.description', 'Execução');

        $this->assertSame($historyAttributes, $history->fresh()->getAttributes());
        $this->assertDatabaseMissing('quote_items', ['id' => $item->id]);
        $this->assertSame(200000, $version->fresh()->total_cents);
    }

    public function test_partial_update_preserves_items_and_empty_list_explicitly_clears_them(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create()->refresh();
        $item = QuoteItem::factory()->for($version)->create();

        $this->patchJson('/api/v1/quotes/'.$version->quote_id, ['total_cents' => 0])
            ->assertOk()->assertJsonPath('data.versions.0.items.0.id', $item->id)
            ->assertJsonPath('data.versions.0.description', $version->description)
            ->assertJsonPath('data.versions.0.total_cents', 0);

        $this->patchJson('/api/v1/quotes/'.$version->quote_id, ['items' => []])
            ->assertOk()->assertJsonPath('data.versions.0.items', []);
        $this->assertDatabaseMissing('quote_items', ['id' => $item->id]);
    }

    public function test_items_only_update_also_updates_version_and_quote_timestamps(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create()->refresh();
        $quote = $version->quote->refresh();
        $versionUpdatedAt = $version->updated_at;
        $quoteUpdatedAt = $quote->updated_at;
        $this->travel(1)->hours();

        $this->patchJson('/api/v1/quotes/'.$quote->id, [
            'items' => [['description' => 'Novo item']],
        ])->assertOk()->assertJsonPath('data.versions.0.items.0.description', 'Novo item');

        $this->assertTrue($version->fresh()->updated_at->greaterThan($versionUpdatedAt));
        $this->assertTrue($quote->fresh()->updated_at->greaterThan($quoteUpdatedAt));
        $this->assertSame($version->description, $version->fresh()->description);
        $this->assertSame($version->total_cents, $version->fresh()->total_cents);
    }

    public function test_empty_patch_preserves_timestamps(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create()->refresh();
        $quote = $version->quote->refresh();
        $attributes = $version->getAttributes();
        $quoteAttributes = $quote->getAttributes();
        $this->travel(1)->hours();

        $this->patchJson('/api/v1/quotes/'.$quote->id, [])->assertOk();

        $this->assertSame($attributes, $version->fresh()->getAttributes());
        $this->assertSame($quoteAttributes, $quote->fresh()->getAttributes());
    }

    #[DataProvider('invalidPayloads')]
    public function test_invalid_fields_do_not_change_the_draft(array $payload, string $field): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create()->refresh();
        $attributes = $version->getAttributes();

        $this->patchJson('/api/v1/quotes/'.$version->quote_id, $payload)
            ->assertUnprocessable()->assertJsonValidationErrors($field);

        $this->assertSame($attributes, $version->fresh()->getAttributes());
    }

    public static function invalidPayloads(): array
    {
        return [
            'negative' => [['total_cents' => -1], 'total_cents'],
            'overflow' => [['total_cents' => '9223372036854775808'], 'total_cents'],
            'fraction' => [['total_cents' => 1.5], 'total_cents'],
            'empty description' => [['description' => ''], 'description'],
            'null address' => [['service_address' => null], 'service_address'],
            'invalid terms' => [['payment_terms' => []], 'payment_terms'],
            'null items' => [['items' => null], 'items'],
            'non list' => [['items' => ['key' => ['description' => 'Item']]], 'items'],
            'missing item description' => [['items' => [[]]], 'items.0.description'],
            'extra item field' => [['items' => [['description' => 'Item', 'price' => 10]]], 'items.0'],
        ];
    }

    #[DataProvider('protectedStates')]
    public function test_non_editable_states_are_preserved(string $state): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create();
        $quote = $version->quote;
        match ($state) {
            'sent', 'approved', 'rejected' => $version->update(['status' => $state]),
            'completed' => $quote->update(['work_status' => 'completed', 'completed_at' => now()]),
            'approved link' => $quote->update(['approved_version_id' => $version->id]),
            'sent timestamp' => $version->update(['sent_at' => now()]),
            'approval token' => $version->update(['approval_token_hash' => hash('sha256', 'test')]),
            'approved timestamp' => $version->update(['approved_at' => now()]),
            'cancelled' => QuoteCancellation::factory()->for($quote)->create(),
            'fiscal invoice' => FiscalInvoice::factory()->create(['quote_version_id' => $version->id]),
        };
        $attributes = $version->refresh()->getAttributes();

        $this->patchJson('/api/v1/quotes/'.$quote->id, ['description' => 'Forbidden'])
            ->assertUnprocessable()->assertJsonValidationErrors('quote');

        $this->assertSame($attributes, $version->fresh()->getAttributes());
    }

    public static function protectedStates(): array
    {
        return array_map(fn (string $state): array => [$state], [
            'sent', 'approved', 'rejected', 'completed', 'approved link', 'sent timestamp', 'approval token',
            'approved timestamp', 'cancelled', 'fiscal invoice',
        ]);
    }

    public function test_missing_version_and_missing_quote_are_rejected(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();
        $this->patchJson('/api/v1/quotes/'.$quote->id, ['description' => 'Test'])
            ->assertUnprocessable()->assertJsonValidationErrors('quote');
        $this->patchJson('/api/v1/quotes/9223372036854775808', ['description' => 'Test'])->assertNotFound();
    }

    public function test_unauthenticated_update_is_rejected(): void
    {
        $version = QuoteVersion::factory()->create();
        $this->patchJson('/api/v1/quotes/'.$version->quote_id, ['total_cents' => -1])->assertUnauthorized();
    }

    public function test_persistence_failure_rolls_back_fields_and_replaced_items(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create()->refresh();
        $item = QuoteItem::factory()->for($version)->create();
        $attributes = $version->getAttributes();
        $repository = Mockery::mock(QuoteRepository::class)->makePartial();
        $repository->shouldReceive('updateDraft')->once()->andReturnUsing(
            function (Quote $quote, QuoteVersion $draft, array $data, ?array $items): never {
                (new QuoteRepository)->updateDraft($quote, $draft, $data, $items);
                throw new RuntimeException('Simulated update failure');
            },
        );
        $this->instance(QuoteRepositoryContract::class, $repository);
        $this->withoutExceptionHandling();

        try {
            $this->patchJson('/api/v1/quotes/'.$version->quote_id, [
                'total_cents' => 42, 'items' => [['description' => 'Replacement']],
            ]);
            $this->fail('Expected persistence failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated update failure', $exception->getMessage());
        }

        $this->assertSame($attributes, $version->fresh()->getAttributes());
        $this->assertSame([$item->id], $version->items()->pluck('id')->all());
    }
}
