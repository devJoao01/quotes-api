<?php

declare(strict_types=1);

namespace Tests\Feature\Quotes;

use App\Modules\Fiscal\Models\FiscalInvoice;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteCancellation;
use App\Modules\Quotes\Models\QuoteVersion;
use App\Modules\Quotes\Repositories\Contracts\QuoteRepositoryContract;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class DecideQuoteTest extends TestCase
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

    #[DataProvider('successfulDecisions')]
    public function test_guest_decides_using_the_same_signed_get_url(string $decision, ?string $feedback, bool $includeFeedback): void
    {
        $this->travelTo(now()->startOfSecond());
        $version = QuoteVersion::factory()->sent()->create(['approval_token_hash' => null]);
        $quote = $version->quote;
        $url = $this->signedUrl($version);
        $this->getJson($url)->assertOk()->assertJsonPath('data.id', $version->id);
        $this->travel(2)->seconds();
        $payload = ['decision' => $decision];
        if ($includeFeedback) {
            $payload['feedback'] = $feedback;
        }

        $this->postJson($url, $payload)->assertOk()
            ->assertJsonPath('message', __('quotes.decision_recorded'))
            ->assertJsonPath('data.id', $version->id)
            ->assertJsonPath('data.quote_id', $quote->id)
            ->assertJsonPath('data.status', $decision)
            ->assertJsonPath('data.client_feedback', $feedback)
            ->assertJsonPath('data.sent_at', $version->sent_at->toIso8601String())
            ->assertJsonPath('data.approved_at', $decision === 'approved' ? now()->toIso8601String() : null)
            ->assertJsonPath('data.updated_at', now()->toIso8601String())
            ->assertJsonMissingPath('data.approval_token_hash');

        $fresh = $version->fresh();
        $this->assertSame($decision, $fresh->status);
        $this->assertSame($feedback, $fresh->client_feedback);
        $this->assertTrue($fresh->updated_at->greaterThan($version->updated_at));
        $this->assertTrue($quote->fresh()->updated_at->greaterThan($quote->updated_at));
        $this->assertSame($decision === 'approved' ? $version->id : null, $quote->fresh()->approved_version_id);
        if ($decision === 'approved') {
            $this->assertTrue($fresh->approved_at->equalTo(now()));

            return;
        }

        $this->assertNull($fresh->approved_at);
    }

    public static function successfulDecisions(): array
    {
        return [
            'approved with feedback' => ['approved', 'Pode iniciar.', true],
            'rejected with feedback' => ['rejected', 'Valor acima do previsto.', true],
            'approved nullable feedback' => ['approved', null, true],
            'rejected nullable feedback' => ['rejected', null, true],
            'approved omitted feedback' => ['approved', null, false],
            'rejected omitted feedback' => ['rejected', null, false],
            'feedback boundary' => ['approved', str_repeat('a', 2000), true],
        ];
    }

    public function test_body_version_cannot_override_the_signed_query(): void
    {
        $version = QuoteVersion::factory()->sent()->create();
        $other = QuoteVersion::factory()->sent()->create()->refresh();
        $attributes = $other->getAttributes();
        $this->postJson($this->signedUrl($version), ['decision' => 'approved', 'version' => $other->id])
            ->assertOk()->assertJsonPath('data.id', $version->id);
        $this->assertSame('approved', $version->fresh()->status);
        $this->assertSame($attributes, $other->fresh()->getAttributes());
        $this->assertNull($other->quote->fresh()->approved_version_id);
    }

    #[DataProvider('invalidLinks')]
    public function test_invalid_links_are_forbidden_without_mutations(string $kind): void
    {
        $version = QuoteVersion::factory()->sent()->create();
        $url = match ($kind) {
            'unsigned' => '/api/v1/quotes/'.$version->quote_id.'/approval?version='.$version->id,
            'expired' => URL::temporarySignedRoute('quotes.approval', now()->subMinute(), ['quote' => $version->quote_id, 'version' => $version->id]),
            'tampered query' => $this->signedUrl($version).'&extra=changed',
            'tampered version' => str_replace('version='.$version->id, 'version=9223372036854775807', $this->signedUrl($version)),
            'tampered quote' => str_replace('/quotes/'.$version->quote_id.'/', '/quotes/'.Quote::factory()->create()->id.'/', $this->signedUrl($version)),
        };
        $this->assertRejectedWithoutMutation($version, $url, ['decision' => 'approved'], 403);
    }

    public static function invalidLinks(): array
    {
        return array_map(fn (string $kind): array => [$kind], ['unsigned', 'expired', 'tampered query', 'tampered version', 'tampered quote']);
    }

    public function test_signed_query_version_is_required_even_when_body_supplies_it(): void
    {
        $version = QuoteVersion::factory()->sent()->create();
        $url = URL::temporarySignedRoute('quotes.approval', now()->addHour(), ['quote' => $version->quote_id]);
        $this->assertRejectedWithoutMutation($version, $url, ['decision' => 'approved', 'version' => $version->id]);
    }

    public function test_decision_and_feedback_are_read_only_from_the_body(): void
    {
        $version = QuoteVersion::factory()->sent()->create();
        $url = URL::temporarySignedRoute('quotes.approval', now()->addHour(), [
            'quote' => $version->quote_id, 'version' => $version->id,
            'decision' => 'approved', 'feedback' => 'Query feedback',
        ]);
        $this->assertRejectedWithoutMutation($version, $url, []);
        $this->postJson($url, ['decision' => 'rejected'])->assertOk()
            ->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.client_feedback', null);
        $this->assertNull($version->fresh()->client_feedback);
        $this->assertNull($version->fresh()->approved_at);
        $this->assertNull($version->quote->fresh()->approved_version_id);
    }

    #[DataProvider('invalidPayloads')]
    public function test_invalid_request_is_rejected_without_mutations(array $payload, string $field): void
    {
        $version = QuoteVersion::factory()->sent()->create()->refresh();
        $attributes = $version->getAttributes();
        $quoteAttributes = $version->quote->getAttributes();
        $this->postJson($this->signedUrl($version), $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame($attributes, $version->fresh()->getAttributes());
        $this->assertSame($quoteAttributes, $version->quote->fresh()->getAttributes());
    }

    public static function invalidPayloads(): array
    {
        return [
            'missing decision' => [[], 'decision'],
            'null decision' => [['decision' => null], 'decision'],
            'unknown decision' => [['decision' => 'sent'], 'decision'],
            'uppercase decision' => [['decision' => 'APPROVED'], 'decision'],
            'array decision' => [['decision' => ['approved']], 'decision'],
            'numeric decision' => [['decision' => 1], 'decision'],
            'array feedback' => [['decision' => 'approved', 'feedback' => ['text']], 'feedback'],
            'numeric feedback' => [['decision' => 'approved', 'feedback' => 123], 'feedback'],
            'long feedback' => [['decision' => 'rejected', 'feedback' => str_repeat('a', 2001)], 'feedback'],
        ];
    }

    #[DataProvider('blockedStates')]
    public function test_ineligible_versions_and_quotes_are_preserved(string $state): void
    {
        $version = QuoteVersion::factory()->sent()->create();
        match ($state) {
            'draft', 'approved', 'rejected' => $version->update(['status' => $state]),
            'old version' => QuoteVersion::factory()->for($version->quote)->create(['version_number' => 2]),
            'cancelled' => QuoteCancellation::factory()->for($version->quote)->create(),
            'closed' => $version->quote->update(['work_status' => 'completed', 'completed_at' => now()]),
            'already approved quote' => $version->quote->update(['approved_version_id' => $version->id]),
            'missing sent timestamp' => $version->update(['sent_at' => null]),
            'existing approval timestamp' => $version->update(['approved_at' => now()]),
            'completion timestamp' => $version->quote->update(['completed_at' => now()]),
            'fiscal invoice' => FiscalInvoice::factory()->create(['quote_version_id' => $version->id]),
        };
        $this->assertRejectedWithoutMutation($version, $this->signedUrl($version), ['decision' => 'approved']);
    }

    public static function blockedStates(): array
    {
        return array_map(fn (string $state): array => [$state], [
            'draft', 'approved', 'rejected', 'old version', 'cancelled', 'closed', 'already approved quote',
            'missing sent timestamp', 'existing approval timestamp', 'completion timestamp', 'fiscal invoice',
        ]);
    }

    public function test_body_cannot_control_status_approval_fields_or_quote_contents(): void
    {
        $version = QuoteVersion::factory()->sent()->create();
        $this->postJson($this->signedUrl($version), [
            'decision' => 'rejected', 'feedback' => 'Recusado',
            'status' => 'approved', 'approved_at' => now()->toIso8601String(),
            'approved_version_id' => $version->id, 'total_cents' => 1,
        ])->assertOk()->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.approved_at', null)
            ->assertJsonPath('data.total_cents', $version->total_cents);
        $this->assertNull($version->quote->fresh()->approved_version_id);
    }

    public function test_missing_or_foreign_signed_version_cannot_decide_a_quote(): void
    {
        $version = QuoteVersion::factory()->sent()->create();
        $other = QuoteVersion::factory()->sent()->create()->refresh();
        $attributes = $other->getAttributes();
        foreach ([$other->id, '9223372036854775807', 'invalid'] as $versionId) {
            $url = URL::temporarySignedRoute('quotes.approval', now()->addHour(), ['quote' => $version->quote_id, 'version' => $versionId]);
            $this->assertRejectedWithoutMutation($version, $url, ['decision' => 'approved']);
        }
        $this->assertSame($attributes, $other->fresh()->getAttributes());
        $this->assertNull($other->quote->fresh()->approved_version_id);
    }

    #[DataProvider('decisionOrders')]
    public function test_replay_and_crossed_decisions_preserve_the_first_result(string $first, string $second): void
    {
        $version = QuoteVersion::factory()->sent()->create();
        $url = $this->signedUrl($version);
        $this->postJson($url, ['decision' => $first, 'feedback' => 'First decision'])->assertOk();
        $this->travel(2)->seconds();
        $this->assertRejectedWithoutMutation($version, $url, ['decision' => $second, 'feedback' => 'Overwrite attempt']);
    }

    public static function decisionOrders(): array
    {
        return [['approved', 'approved'], ['rejected', 'rejected'], ['approved', 'rejected'], ['rejected', 'approved']];
    }

    public function test_repository_failure_rolls_back_both_version_and_quote_changes(): void
    {
        $version = QuoteVersion::factory()->sent()->create()->refresh();
        $quote = $version->quote->refresh();
        $versionAttributes = $version->getAttributes();
        $quoteAttributes = $quote->getAttributes();
        $repository = Mockery::mock($this->app->make(QuoteRepositoryContract::class))->makePartial();
        $repository->shouldReceive('recordDecision')->once()
            ->withArgs(fn (Quote $target, QuoteVersion $selected, string $decision, ?string $feedback): bool => $target->is($quote) && $selected->is($version) && $decision === 'approved' && $feedback === 'Confirmed')
            ->andReturnUsing(function (Quote $target, QuoteVersion $selected, string $decision, ?string $feedback): QuoteVersion {
                $selected->update(['status' => $decision, 'client_feedback' => $feedback, 'approved_at' => now()]);
                $target->update(['approved_version_id' => $selected->id]);
                throw new RuntimeException('Simulated decision persistence failure');
            });
        $this->app->instance(QuoteRepositoryContract::class, $repository);
        $url = $this->signedUrl($version);
        $this->withoutExceptionHandling();

        try {
            $this->postJson($url, ['decision' => 'approved', 'feedback' => 'Confirmed']);
            $this->fail('Expected decision persistence failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated decision persistence failure', $exception->getMessage());
        }

        $this->assertSame($versionAttributes, $version->fresh()->getAttributes());
        $this->assertSame($quoteAttributes, $quote->fresh()->getAttributes());
    }

    private function signedUrl(QuoteVersion $version): string
    {
        return URL::temporarySignedRoute('quotes.approval', now()->addHour(), ['quote' => $version->quote_id, 'version' => $version->id]);
    }

    private function assertRejectedWithoutMutation(QuoteVersion $version, string $url, array $payload, int $status = 422): void
    {
        $attributes = $version->refresh()->getAttributes();
        $quoteAttributes = $version->quote->refresh()->getAttributes();
        $this->postJson($url, $payload)->assertStatus($status);
        $this->assertSame($attributes, $version->fresh()->getAttributes());
        $this->assertSame($quoteAttributes, $version->quote->fresh()->getAttributes());
    }
}
