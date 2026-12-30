<?php

declare(strict_types=1);

namespace Tests\Feature\Quotes;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Finance\Models\Expense;
use App\Modules\Finance\Models\Receipt;
use App\Modules\Fiscal\Models\FiscalInvoice;
use App\Modules\Materials\Models\QuoteMaterial;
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

class DeleteQuoteTest extends TestCase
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

    public function test_real_token_deletes_only_the_draft_and_its_items_preserving_the_client(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('delete-quote');
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create();
        $items = QuoteItem::factory()->count(2)->for($version)->create();
        $other = QuoteVersion::factory()->create();
        $otherItem = QuoteItem::factory()->for($other)->create();
        $client = $version->quote->client->refresh();
        $clientAttributes = $client->getAttributes();

        $this->deleteJson('/api/v1/quotes/000'.$version->quote_id, [], [
            'Authorization' => 'Bearer '.$token->plainTextToken,
        ])->assertOk()->assertExactJson(['message' => __('quotes.deleted')]);

        $this->assertDatabaseMissing('quotes', ['id' => $version->quote_id]);
        $this->assertDatabaseMissing('quote_versions', ['id' => $version->id]);
        foreach ($items as $item) {
            $this->assertDatabaseMissing('quote_items', ['id' => $item->id]);
        }
        $this->assertSame($clientAttributes, $client->fresh()->getAttributes());
        $this->assertModelExists($other);
        $this->assertModelExists($otherItem);
    }

    #[DataProvider('protectedStates')]
    public function test_protected_quotes_are_not_deleted(string $state): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create();
        $item = QuoteItem::factory()->for($version)->create();
        $quote = $version->quote;
        match ($state) {
            'sent', 'approved', 'rejected' => $version->update(['status' => $state]),
            'completed' => $quote->update(['work_status' => 'completed', 'completed_at' => now()]),
            'approved link' => $quote->update(['approved_version_id' => $version->id]),
            'sent timestamp' => $version->update(['sent_at' => now()]),
            'approved timestamp' => $version->update(['approved_at' => now()]),
            'token' => $version->update(['approval_token_hash' => hash('sha256', 'test')]),
            'feedback' => $version->update(['client_feedback' => 'Feedback']),
            'version number' => $version->update(['version_number' => 2]),
            'history' => QuoteVersion::factory()->for($quote)->create(['version_number' => 2]),
            'receipt' => Receipt::factory()->for($quote)->create(),
            'expense' => Expense::factory()->for($quote)->create(),
            'material' => QuoteMaterial::factory()->for($quote)->create(),
            'cancellation' => QuoteCancellation::factory()->for($quote)->create(),
            'invoice' => FiscalInvoice::factory()->create(['quote_version_id' => $version->id]),
        };
        $quoteAttributes = $quote->refresh()->getAttributes();
        $versionAttributes = $version->refresh()->getAttributes();

        $this->deleteJson('/api/v1/quotes/'.$quote->id)
            ->assertUnprocessable()->assertJsonValidationErrors('quote');

        $this->assertSame($quoteAttributes, $quote->fresh()->getAttributes());
        $this->assertSame($versionAttributes, $version->fresh()->getAttributes());
        $this->assertModelExists($item);
    }

    public static function protectedStates(): array
    {
        return array_map(fn (string $state): array => [$state], [
            'sent', 'approved', 'rejected', 'completed', 'approved link', 'sent timestamp',
            'approved timestamp', 'token', 'feedback', 'version number', 'history',
            'receipt', 'expense', 'material', 'cancellation', 'invoice',
        ]);
    }

    public function test_quote_without_a_version_is_preserved(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();
        $this->deleteJson('/api/v1/quotes/'.$quote->id)->assertUnprocessable();
        $this->assertModelExists($quote);
    }

    public function test_repeated_delete_and_bigint_overflow_return_not_found(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create();
        $this->deleteJson('/api/v1/quotes/'.$version->quote_id)->assertOk();
        foreach ([$version->quote_id, '9223372036854775808'] as $id) {
            $this->deleteJson('/api/v1/quotes/'.$id)->assertNotFound()
                ->assertExactJson(['message' => __('quotes.not_found')]);
        }
    }

    public function test_missing_and_invalid_tokens_cannot_delete_a_quote(): void
    {
        $version = QuoteVersion::factory()->create();
        foreach ([[], ['Authorization' => 'Bearer invalid-delete-token']] as $headers) {
            $this->deleteJson('/api/v1/quotes/'.$version->quote_id, [], $headers)->assertUnauthorized();
            $this->assertModelExists($version);
            $this->assertModelExists($version->quote);
        }
    }

    public function test_failure_rolls_back_deletion_of_quote_version_and_items(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create();
        $item = QuoteItem::factory()->for($version)->create();
        $quote = $version->quote;
        $repository = Mockery::mock(QuoteRepository::class)->makePartial();
        $repository->shouldReceive('delete')->once()->andReturnUsing(function (Quote $quote): never {
            (new QuoteRepository)->delete($quote);
            throw new RuntimeException('Simulated deletion failure');
        });
        $this->instance(QuoteRepositoryContract::class, $repository);
        $this->withoutExceptionHandling();

        try {
            $this->deleteJson('/api/v1/quotes/'.$quote->id);
            $this->fail('Expected deletion failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated deletion failure', $exception->getMessage());
        }

        $this->assertModelExists($quote);
        $this->assertModelExists($version);
        $this->assertModelExists($item);
    }
}
