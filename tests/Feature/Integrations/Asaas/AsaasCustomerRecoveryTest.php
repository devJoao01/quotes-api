<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Models\AsaasCustomer;
use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class AsaasCustomerRecoveryTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Asaas recovery tests require PostgreSQL in the testing environment.');
        }

        $this->beginConfiguredDatabaseTransaction();
    }

    #[DataProvider('unknownOutcomes')]
    public function test_unknown_post_outcome_preserves_intent_without_automatic_retry(string $outcome): void
    {
        [$account, $client] = $this->ownedPair();
        $posts = 0;
        $gets = 0;
        Http::fake(function (Request $request) use ($account, $client, $outcome, &$posts, &$gets) {
            if ($request->method() === 'GET') {
                $gets++;
                $this->assertLookup($request, $client);

                return Http::response($this->listing());
            }

            $this->assertSame('POST', $request->method());
            $posts++;
            $intent = $this->intent($account, $client);
            $this->assertSame('creating', $intent->status);
            $this->assertNotNull($intent->creation_started_at);
            $this->assertNull($intent->external_id);
            $this->assertTrue(Str::isUuid($intent->external_reference));
            $this->assertSame($intent->external_reference, $request['externalReference']);
            $this->assertSame($client->document, $request['cpfCnpj']);

            return match ($outcome) {
                'connection' => Http::failedConnection(),
                'server' => Http::response([], 500),
                'malformed' => Http::response('<html>invalid</html>'),
            };
        });

        $this->postJson($this->path($account, $client))->assertServiceUnavailable();
        $intent = $this->intent($account, $client);
        $this->assertSame('uncertain', $intent->status);
        $this->assertNull($intent->external_id);
        $this->assertNull($intent->linked_at);
        $this->assertSame(1, $posts);
        $this->assertSame(1, $gets);

        $this->postJson($this->path($account, $client))->assertConflict();
        $this->assertSame(1, $posts);
        $this->assertSame(2, $gets);
        $this->assertSame($intent->getRawOriginal(), $intent->fresh()->getRawOriginal());
    }

    public static function unknownOutcomes(): array
    {
        return [['connection'], ['server'], ['malformed']];
    }

    #[DataProvider('recoveryCases')]
    public function test_recovery_only_links_matching_reference_without_post(string $status, string $match): void
    {
        [$account, $client] = $this->ownedPair();
        $intent = AsaasCustomer::factory()->for($account, 'account')->for($client)->create([
            'document' => $client->document, 'status' => $status, 'creation_started_at' => now(),
        ]);
        Http::fake(function (Request $request) use ($client, $intent, $match) {
            $this->assertLookup($request, $client);
            $customer = $this->customer($match === 'matching' ? $intent->external_reference : (string) Str::uuid());

            return Http::response($this->listing($match === 'empty' ? [] : [$customer]));
        });

        $response = $this->postJson($this->path($account, $client));
        $this->assertRecoveryOutcome($response, $intent, $match, $status);

        $this->assertSame($intent->external_reference, $intent->fresh()->external_reference);
        Http::assertSentCount(1);
    }

    private function assertRecoveryOutcome(TestResponse $response, AsaasCustomer $intent, string $match, string $status): void
    {
        if ($match === 'matching') {
            $response->assertOk();
            $this->assertSame('linked', $intent->fresh()->status);
            $this->assertSame('cus_recovery123', $intent->fresh()->external_id);
            $this->assertNotNull($intent->fresh()->linked_at);

            return;
        }

        $response->assertConflict();
        $this->assertSame($status, $intent->fresh()->status);
        $this->assertNull($intent->fresh()->external_id);
        $this->assertNull($intent->fresh()->linked_at);
    }

    public static function recoveryCases(): array
    {
        return [
            ['creating', 'matching'], ['creating', 'foreign'], ['creating', 'empty'],
            ['uncertain', 'matching'], ['uncertain', 'foreign'], ['uncertain', 'empty'],
        ];
    }

    public function test_reentrant_endpoint_observes_claim_and_cannot_send_second_post(): void
    {
        [$account, $client] = $this->ownedPair();
        $posts = 0;
        $gets = 0;
        Http::fake(function (Request $request) use ($account, $client, &$posts, &$gets) {
            if ($request->method() === 'GET') {
                $gets++;
                $this->assertLookup($request, $client);

                return Http::response($this->listing());
            }

            $this->assertSame('POST', $request->method());
            $posts++;
            $this->assertSame(1, $posts);
            $intent = $this->intent($account, $client);
            $this->assertSame('creating', $intent->status);
            $this->postJson($this->path($account, $client))->assertConflict();

            return Http::response($this->customer($intent->external_reference));
        });

        $this->postJson($this->path($account, $client))->assertCreated();
        $this->assertSame(1, $posts);
        $this->assertSame(2, $gets);
        $this->assertSame('linked', $this->intent($account, $client)->status);
    }

    public function test_pending_document_mismatch_conflicts_before_http(): void
    {
        [$account, $client] = $this->ownedPair();
        $intent = AsaasCustomer::factory()->for($account, 'account')->for($client)->create(['document' => $client->document])->refresh();
        $client->forceFill(['document' => '11222333000181'])->save();

        $this->postJson($this->path($account, $client))->assertConflict();

        Http::assertNothingSent();
        $this->assertSame($intent->getRawOriginal(), $intent->fresh()->getRawOriginal());
    }

    public function test_confirmed_rejection_allows_retry_only_after_another_lookup_with_same_reference(): void
    {
        [$account, $client] = $this->ownedPair();
        $references = [];
        Http::fake(function (Request $request) use (&$references) {
            if ($request->method() === 'GET') {
                return Http::response($this->listing());
            }
            $references[] = $request['externalReference'];

            return count($references) === 1
                ? Http::response(['errors' => [['code' => 'invalid_object', 'description' => 'not exposed']]], 400)
                : Http::response($this->customer($request['externalReference']));
        });

        $this->postJson($this->path($account, $client))->assertServiceUnavailable();
        $this->assertSame('pending', $this->intent($account, $client)->status);
        $this->postJson($this->path($account, $client))->assertOk()->assertJsonPath('data.status', 'linked');
        $this->assertCount(2, $references);
        $this->assertSame($references[0], $references[1]);
        Http::assertSentCount(4);
    }

    #[DataProvider('changedContext')]
    public function test_context_change_during_post_does_not_finalize_or_repeat_creation(string $change, int $status): void
    {
        [$account, $client] = $this->ownedPair();
        $posts = 0;
        Http::fake(function (Request $request) use ($account, $client, $change, &$posts) {
            if ($request->method() === 'GET') {
                return Http::response($this->listing());
            }
            $posts++;
            match ($change) {
                'disconnect' => $account->update(['disconnected_at' => now(), 'api_key' => null, 'connection_version' => (string) Str::uuid()]),
                'rotate' => $account->update(['connection_version' => (string) Str::uuid()]),
                'document' => $client->update(['document' => '11222333000181']),
            };

            return Http::response($this->customer($request['externalReference']));
        });

        $this->postJson($this->path($account, $client))->assertStatus($status);
        $this->assertSame('creating', $this->intent($account, $client)->status);
        $this->assertNull($this->intent($account, $client)->external_id);
        $this->assertNull($this->intent($account, $client)->linked_at);
        $this->postJson($this->path($account, $client))->assertStatus($change === 'disconnect' ? 422 : 409);
        $this->assertSame(1, $posts);
    }

    public static function changedContext(): array
    {
        return [['disconnect', 422], ['rotate', 422], ['document', 409]];
    }

    public function test_abort_proven_before_http_can_be_retried_after_rotation(): void
    {
        [$account, $client] = $this->ownedPair();
        $changed = false;
        Event::listen('eloquent.updated: '.AsaasCustomer::class, function (AsaasCustomer $intent) use ($account, &$changed): void {
            if ($intent->status === 'creating' && ! $changed) {
                $changed = true;
                $account->update(['connection_version' => (string) Str::uuid()]);
            }
        });
        $posts = 0;
        Http::fake(function (Request $request) use (&$posts) {
            if ($request->method() === 'GET') {
                return Http::response($this->listing());
            }
            $posts++;

            return Http::response($this->customer($request['externalReference']));
        });

        $this->postJson($this->path($account, $client))->assertUnprocessable();
        $this->assertSame('pending', $this->intent($account, $client)->status);
        $this->assertSame(0, $posts);
        $this->postJson($this->path($account, $client))->assertOk()->assertJsonPath('data.status', 'linked');
        $this->assertSame(1, $posts);
    }

    public function test_local_failure_after_successful_post_recovers_without_creating_again(): void
    {
        [$account, $client] = $this->ownedPair();
        $failWrite = true;
        Event::listen('eloquent.updating: '.AsaasCustomer::class, function (AsaasCustomer $intent) use (&$failWrite): void {
            if ($intent->status === 'linked' && $failWrite) {
                throw new RuntimeException('Simulated local persistence failure.');
            }
        });
        $posts = 0;
        $remoteCustomer = null;
        Http::fake(function (Request $request) use (&$posts, &$remoteCustomer) {
            if ($request->method() === 'GET') {
                return Http::response($this->listing($remoteCustomer === null ? [] : [$remoteCustomer]));
            }
            $posts++;
            $remoteCustomer = $this->customer($request['externalReference']);

            return Http::response($remoteCustomer);
        });

        $this->withoutExceptionHandling();
        try {
            $this->postJson($this->path($account, $client));
            $this->fail('Expected the simulated persistence failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated local persistence failure.', $exception->getMessage());
        }
        $this->assertSame('creating', $this->intent($account, $client)->status);
        $this->assertNull($this->intent($account, $client)->external_id);
        $failWrite = false;
        $this->withExceptionHandling();

        $this->postJson($this->path($account, $client))->assertOk()->assertJsonPath('data.status', 'linked');
        $this->assertSame(1, $posts);
        Http::assertSentCount(3);
    }

    #[DataProvider('invalidLinkedCustomers')]
    public function test_linked_customer_must_still_exist_and_match_without_replacement(string $change): void
    {
        [$account, $client] = $this->ownedPair();
        $intent = AsaasCustomer::factory()->for($account, 'account')->for($client)->create([
            'status' => 'linked', 'external_id' => 'cus_recovery123', 'linked_at' => now(),
        ])->refresh();
        $remote = $this->customer($intent->external_reference);
        $remote = match ($change) {
            'deleted' => [...$remote, 'deleted' => true],
            'document' => [...$remote, 'cpfCnpj' => '11222333000181'],
            default => $remote,
        };
        Http::fake(['*' => Http::response($remote, $change === 'missing' ? 404 : 200)]);

        $this->postJson($this->path($account, $client))->assertConflict();
        $this->assertSame($intent->getRawOriginal(), $intent->fresh()->getRawOriginal());
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api-sandbox.asaas.com/v3/customers/cus_recovery123');
        Http::assertSentCount(1);
    }

    public static function invalidLinkedCustomers(): array
    {
        return [['missing'], ['deleted'], ['document']];
    }

    #[DataProvider('existingLinkPaths')]
    public function test_get_success_still_revalidates_client_before_returning(bool $linked): void
    {
        [$account, $client] = $this->ownedPair();
        if ($linked) {
            AsaasCustomer::factory()->for($account, 'account')->for($client)->create([
                'status' => 'linked', 'external_id' => 'cus_recovery123', 'linked_at' => now(),
            ]);
        }
        Http::fake(function (Request $request) use ($client, $linked) {
            $this->assertSame('GET', $request->method());
            $client->update(['document' => '11222333000181']);
            $customer = $this->customer((string) Str::uuid());
            if ($linked) {
                return Http::response($customer);
            }

            return Http::response($this->listing([$customer]));
        });

        $this->postJson($this->path($account, $client))->assertConflict();
        $intent = $this->intent($account, $client);
        $this->assertSame('24971563792', $intent->document);
        $this->assertSame($linked ? 'linked' : 'pending', $intent->status);
        Http::assertSentCount(1);
    }

    public static function existingLinkPaths(): array
    {
        return [['linked' => true], ['linked' => false]];
    }

    #[DataProvider('invalidCreatedCustomers')]
    public function test_inconsistent_post_result_is_not_linked_or_automatically_created_again(string $change): void
    {
        [$account, $client] = $this->ownedPair();
        $posts = 0;
        Http::fake(function (Request $request) use ($change, &$posts) {
            if ($request->method() === 'GET') {
                return Http::response($this->listing());
            }
            $posts++;
            $remote = $this->customer($request['externalReference']);
            $remote = match ($change) {
                'reference' => [...$remote, 'externalReference' => (string) Str::uuid()],
                'document' => [...$remote, 'cpfCnpj' => '11222333000181'],
                'deleted' => [...$remote, 'deleted' => true],
            };

            return Http::response($remote);
        });

        $this->postJson($this->path($account, $client))->assertConflict();
        $intent = $this->intent($account, $client);
        $this->assertSame('creating', $intent->status);
        $this->assertNull($intent->external_id);
        $this->postJson($this->path($account, $client))->assertConflict();
        $this->assertSame(1, $posts);
        Http::assertSentCount(3);
    }

    public static function invalidCreatedCustomers(): array
    {
        return [['reference'], ['document'], ['deleted']];
    }

    /** @return array{AsaasAccount, Client} */
    private function ownedPair(): array
    {
        $user = User::factory()->create();
        $account = AsaasAccount::factory()->for($user)->create();
        $client = Client::factory()->for($user)->create(['document' => '24971563792']);
        Sanctum::actingAs($user);

        return [$account, $client];
    }

    private function intent(AsaasAccount $account, Client $client): AsaasCustomer
    {
        return AsaasCustomer::query()->where('asaas_account_id', $account->id)->where('client_id', $client->id)->sole();
    }

    private function path(AsaasAccount $account, Client $client): string
    {
        return '/api/v1/integrations/asaas/accounts/'.$account->id.'/clients/'.$client->id.'/customer';
    }

    private function assertLookup(Request $request, Client $client): void
    {
        $this->assertSame('GET', $request->method());
        $this->assertSame('https://api-sandbox.asaas.com/v3/customers', strtok($request->url(), '?'));
        $this->assertSame($client->document, $request['cpfCnpj']);
        $this->assertSame('', $request->body());
    }

    /** @return array<string, mixed> */
    private function customer(string $reference): array
    {
        return [
            'object' => 'customer', 'id' => 'cus_recovery123', 'name' => 'Cliente teste',
            'cpfCnpj' => '24971563792', 'externalReference' => $reference, 'deleted' => false,
        ];
    }

    /** @param list<array<string, mixed>> $customers */
    private function listing(array $customers = []): array
    {
        return [
            'object' => 'list', 'data' => $customers, 'totalCount' => count($customers),
            'hasMore' => false, 'limit' => 2, 'offset' => 0,
        ];
    }
}
