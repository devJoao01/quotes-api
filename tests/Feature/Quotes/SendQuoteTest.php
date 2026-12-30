<?php

declare(strict_types=1);

namespace Tests\Feature\Quotes;

use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use App\Modules\Quotes\Models\Quote;
use App\Modules\Quotes\Models\QuoteItem;
use App\Modules\Quotes\Models\QuoteVersion;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SendQuoteTest extends TestCase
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

    public function test_real_token_sends_latest_draft_and_returns_a_signed_expiring_link(): void
    {
        $user = User::factory()->create();
        $this->travelTo(now()->startOfSecond());
        $token = $user->createToken('send-quote');
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();
        $old = QuoteVersion::factory()->for($quote)->create()->refresh();
        $latest = QuoteVersion::factory()->for($quote)->create(['version_number' => 2]);
        $response = $this->postJson('/api/v1/quotes/'.$quote->id.'/send', [], [
            'Authorization' => 'Bearer '.$token->plainTextToken,
        ])->assertOk()->assertJsonPath('message', __('quotes.sent'));

        $url = $response->json('data.approval_url');
        $this->assertTrue(URL::hasValidSignature(Request::create($url)));
        $this->assertSame(now()->addDays(7)->toIso8601String(), $response->json('data.expires_at'));
        $this->assertSame('sent', $latest->fresh()->status);
        $this->assertTrue($latest->fresh()->sent_at->equalTo(now()));
        $this->assertNull($latest->fresh()->approval_token_hash);
        $this->assertSame($old->getAttributes(), $old->fresh()->getAttributes());
        $this->assertNull($quote->fresh()->approved_version_id);
    }

    public function test_signed_link_reads_only_its_sent_version_without_login_or_approval(): void
    {
        $version = QuoteVersion::factory()->sent()->create()->refresh();
        $last = QuoteItem::factory()->for($version)->create(['position' => 2]);
        $first = QuoteItem::factory()->for($version)->create(['position' => 0]);
        QuoteVersion::factory()->for($version->quote)->create(['version_number' => 2]);
        $attributes = $version->getAttributes();
        $url = $this->signedUrl($version);

        $this->getJson($url)->assertOk()->assertJsonPath('data.id', $version->id)
            ->assertJsonPath('data.status', 'sent')
            ->assertJsonPath('data.items.0.id', $first->id)->assertJsonPath('data.items.1.id', $last->id)
            ->assertJsonMissingPath('data.approval_token_hash')->assertJsonMissingPath('data.versions');
        $this->assertSame($attributes, $version->fresh()->getAttributes());
        $this->assertNull($version->quote->fresh()->approved_version_id);
    }

    public function test_expired_unsigned_and_tampered_links_are_forbidden(): void
    {
        $version = QuoteVersion::factory()->sent()->create();
        $url = $this->signedUrl($version);
        $this->getJson($url.'&extra=changed')->assertForbidden();
        $this->getJson('/api/v1/quotes/'.$version->quote_id.'/approval?version='.$version->id)->assertForbidden();
        $expired = URL::temporarySignedRoute('quotes.approval', now()->subMinute(), [
            'quote' => $version->quote_id, 'version' => $version->id,
        ]);
        $this->getJson($expired)->assertForbidden();
        $other = QuoteVersion::factory()->sent()->create();
        $changed = str_replace('version='.$version->id, 'version='.$other->id, $url);
        $this->getJson($changed)->assertForbidden();
    }

    public function test_json_body_cannot_override_the_signed_version_parameter(): void
    {
        $version = QuoteVersion::factory()->sent()->create();
        $other = QuoteVersion::factory()->sent()->create();
        $this->json('GET', $this->signedUrl($version), ['version' => $other->id])
            ->assertOk()->assertJsonPath('data.id', $version->id);
    }

    public function test_draft_and_versions_belonging_to_other_quotes_are_not_exposed(): void
    {
        $draft = QuoteVersion::factory()->create();
        $this->getJson($this->signedUrl($draft))->assertNotFound();
        $other = QuoteVersion::factory()->sent()->create();
        $url = URL::temporarySignedRoute('quotes.approval', now()->addHour(), [
            'quote' => $draft->quote_id, 'version' => $other->id,
        ]);
        $this->getJson($url)->assertNotFound();
    }

    public function test_sent_draft_cannot_be_sent_again_edited_or_deleted(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create();
        $path = '/api/v1/quotes/'.$version->quote_id;
        $this->postJson($path.'/send')->assertOk();
        $attributes = $version->refresh()->getAttributes();
        $this->postJson($path.'/send')->assertUnprocessable();
        $this->patchJson($path, ['description' => 'Changed'])->assertUnprocessable();
        $this->deleteJson($path)->assertUnprocessable();
        $this->assertSame($attributes, $version->fresh()->getAttributes());
    }

    #[DataProvider('blockedStates')]
    public function test_non_sendable_states_are_preserved(string $state): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create();
        match ($state) {
            'sent', 'approved', 'rejected' => $version->update(['status' => $state]),
            'completed' => $version->quote->update(['work_status' => 'completed']),
            'approved link' => $version->quote->update(['approved_version_id' => $version->id]),
        };
        $attributes = $version->refresh()->getAttributes();
        $this->postJson('/api/v1/quotes/'.$version->quote_id.'/send')
            ->assertUnprocessable()->assertJsonValidationErrors('quote');
        $this->assertSame($attributes, $version->fresh()->getAttributes());
    }

    public static function blockedStates(): array
    {
        return array_map(fn (string $state): array => [$state], ['sent', 'approved', 'rejected', 'completed', 'approved link']);
    }

    public function test_missing_version_quote_and_authentication_are_handled(): void
    {
        $user = User::factory()->create();
        $quote = Quote::factory()->for(Client::factory()->for($user))->create();
        $this->postJson('/api/v1/quotes/'.$quote->id.'/send')->assertUnauthorized();
        Sanctum::actingAs($user);
        $this->postJson('/api/v1/quotes/'.$quote->id.'/send')->assertUnprocessable();
        $this->postJson('/api/v1/quotes/9223372036854775808/send')->assertNotFound();
    }

    public function test_signing_failure_rolls_back_the_sent_state(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $version = QuoteVersion::factory()->for(Quote::factory()->for(Client::factory()->for($user)))->create()->refresh();
        $attributes = $version->getAttributes();
        $urlGenerator = Mockery::mock(URL::getFacadeRoot());
        $urlGenerator->shouldReceive('temporarySignedRoute')->once()
            ->andThrow(new RuntimeException('Simulated signing failure'));
        URL::swap($urlGenerator);
        $this->withoutExceptionHandling();

        try {
            $this->postJson('/api/v1/quotes/'.$version->quote_id.'/send');
            $this->fail('Expected signing failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated signing failure', $exception->getMessage());
        }

        $this->assertSame($attributes, $version->fresh()->getAttributes());
    }

    private function signedUrl(QuoteVersion $version): string
    {
        return URL::temporarySignedRoute('quotes.approval', now()->addHour(), [
            'quote' => $version->quote_id, 'version' => $version->id,
        ]);
    }
}
