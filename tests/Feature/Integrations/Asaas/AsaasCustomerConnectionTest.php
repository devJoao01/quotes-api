<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Models\AsaasCustomer;
use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use LogicException;
use Tests\TestCase;

class AsaasCustomerConnectionTest extends TestCase
{
    use DatabaseTransactions {
        beginDatabaseTransaction as private beginConfiguredDatabaseTransaction;
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.asaas.api_key' => 'fake-global-key-not-used']);
    }

    public function beginDatabaseTransaction(): void
    {
        if (! $this->app->environment('testing') || DB::connection()->getDriverName() !== 'pgsql') {
            throw new LogicException('Asaas connection tests require PostgreSQL in the testing environment.');
        }

        $this->beginConfiguredDatabaseTransaction();
    }

    public function test_authentication_is_required(): void
    {
        $this->postJson($this->path(1, 1))->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_foreign_account_and_client_are_hidden_without_network(): void
    {
        [$account, $client] = $this->ownedPair();
        $foreignAccount = AsaasAccount::factory()->create();
        $foreignClient = Client::factory()->create(['document' => null]);
        $unownedClient = Client::factory()->create(['user_id' => null]);
        $this->postJson($this->path($foreignAccount->id, $client->id))->assertNotFound();
        $this->postJson($this->path($account->id, $foreignClient->id))->assertNotFound();
        $this->postJson($this->path($account->id, $unownedClient->id))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_missing_document_cannot_be_supplied_by_payload(): void
    {
        [$account, $client] = $this->ownedPair(['document' => null]);
        $this->postJson($this->path($account->id, $client->id), ['document' => '24971563792', 'cpfCnpj' => '24971563792'])
            ->assertUnprocessable()->assertJsonValidationErrors('document');
        Http::assertNothingSent();
    }

    public function test_disconnected_account_never_falls_back_to_global_key(): void
    {
        [$account, $client] = $this->ownedPair([], ['api_key' => null, 'disconnected_at' => now()]);
        $this->postJson($this->path($account->id, $client->id))->assertUnprocessable()->assertJsonValidationErrors('asaas_account');
        Http::assertNothingSent();
    }

    public function test_unique_match_is_persisted_and_repeated_connection_only_fetches_customer(): void
    {
        [$account, $client] = $this->ownedPair();
        Http::fakeSequence()->push($this->listing([$this->customer()]))->push($this->customer());

        $first = $this->postJson($this->path($account->id, $client->id))->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private');
        $link = $this->assertLinked($account, $client);
        $first->assertJsonPath('data.id', $link->id)->assertJsonPath('data.client_id', $client->id)
            ->assertJsonPath('data.asaas_account_id', $account->id)->assertJsonPath('data.external_id', 'cus_connection123')
            ->assertJsonPath('data.status', 'linked');
        $this->assertEqualsCanonicalizing(['id', 'client_id', 'asaas_account_id', 'external_id', 'status', 'linked_at'], array_keys($first->json('data')));
        $this->assertSame($link->linked_at->getTimestamp(), CarbonImmutable::parse($first->json('data.linked_at'))->getTimestamp());
        $reference = $link->external_reference;
        $second = $this->postJson($this->path($account->id, $client->id))->assertOk();
        $this->assertSame($first->json('data'), $second->json('data'));
        $this->assertSame($reference, $link->fresh()->external_reference);
        Http::assertSent(fn (Request $request): bool => $this->isLookup($request, $client));
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api-sandbox.asaas.com/v3/customers/cus_connection123');
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
        Http::assertSentCount(2);
    }

    public function test_unique_indexes_protect_customer_identity_and_operation_reference(): void
    {
        $uniqueIndexes = collect(Schema::getIndexes('asaas_customers'))->where('unique', true)->pluck('columns')->all();
        foreach ([['asaas_account_id', 'client_id'], ['asaas_account_id', 'document'], ['asaas_account_id', 'external_id'], ['external_reference']] as $columns) {
            $this->assertContains($columns, $uniqueIndexes);
        }
        $foreignKeys = collect(Schema::getForeignKeys('asaas_customers'))->keyBy(fn (array $foreignKey): string => $foreignKey['columns'][0]);
        $this->assertSame('restrict', $foreignKeys['client_id']['on_delete']);
        $this->assertSame('restrict', $foreignKeys['asaas_account_id']['on_delete']);
        Http::assertNothingSent();
    }

    public function test_document_reserved_for_another_client_is_not_reused_or_sent_again(): void
    {
        [$account, $client] = $this->ownedPair();
        $intent = AsaasCustomer::factory()->for($account, 'account')->for($client)->create()->refresh();
        $client->update(['document' => '11222333000181']);
        $replacement = Client::factory()->for($account->user)->create(['document' => $intent->document]);

        $this->postJson($this->path($account->id, $replacement->id))->assertConflict();
        $this->assertSame($intent->getRawOriginal(), $intent->fresh()->getRawOriginal());
        $this->assertDatabaseMissing('asaas_customers', ['client_id' => $replacement->id]);
        Http::assertNothingSent();
    }

    public function test_empty_lookup_creates_from_local_client_ignoring_spoofed_payload(): void
    {
        [$account, $client] = $this->ownedPair(['email' => 'joao@example.com', 'phone' => '41999999999']);
        $requests = [];
        Http::fake(function (Request $request) use (&$requests, $client) {
            $requests[] = $request;
            $this->assertTrue($request->hasHeader('access_token', 'fake-asaas-account-key'));
            if (count($requests) === 1) {
                $this->assertTrue($this->isLookup($request, $client));

                return Http::response($this->listing([]));
            }
            $this->assertSame('POST', $request->method());
            $this->assertSame('https://api-sandbox.asaas.com/v3/customers', $request->url());
            $this->assertTrue(Str::isUuid($request['externalReference']));

            return Http::response([...$this->customer(), 'externalReference' => $request['externalReference']]);
        });

        $this->postJson($this->path($account->id, $client->id), [
            'name' => 'Spoofed name', 'document' => '11222333000181', 'cpfCnpj' => '11222333000181',
            'email' => 'spoof@example.com', 'phone' => '11999999999', 'notificationDisabled' => false,
            'externalReference' => 'spoofed-reference', 'external_id' => 'cus_spoofed',
            'api_key' => 'fake-spoofed-key', 'access_token' => 'fake-spoofed-key', 'environment' => 'production',
        ])->assertCreated()->assertJsonPath('data.status', 'linked');
        $link = $this->assertLinked($account, $client);
        $this->assertCount(2, $requests);
        $this->assertEquals([
            'name' => $client->name, 'cpfCnpj' => $client->document, 'email' => $client->email,
            'mobilePhone' => $client->phone, 'externalReference' => $link->external_reference, 'notificationDisabled' => true,
        ], $requests[1]->data());
        Http::assertSentCount(2);
    }

    public function test_duplicate_matches_return_conflict_without_remote_post(): void
    {
        [$account, $client] = $this->ownedPair();
        Http::fakeSequence()->push($this->listing([$this->customer(), [...$this->customer(), 'id' => 'cus_duplicate456']]));
        $this->postJson($this->path($account->id, $client->id))->assertConflict();
        Http::assertSent(fn (Request $request): bool => $this->isLookup($request, $client));
        Http::assertSentCount(1);
        $this->assertDatabaseMissing('asaas_customers', ['client_id' => $client->id, 'status' => 'linked']);
    }

    public function test_remote_lookup_failure_returns_unavailable_without_remote_post(): void
    {
        [$account, $client] = $this->ownedPair();
        Http::fakeSequence()->push(['errors' => [['description' => 'private-provider-description']]], 500);
        $response = $this->postJson($this->path($account->id, $client->id))->assertServiceUnavailable();
        $this->assertStringNotContainsString('private-provider-description', $response->getContent());
        Http::assertSent(fn (Request $request): bool => $this->isLookup($request, $client));
        Http::assertSentCount(1);
        $this->assertDatabaseMissing('asaas_customers', ['client_id' => $client->id, 'status' => 'linked']);
    }

    public function test_sandbox_and_production_use_distinct_links_hosts_and_keys(): void
    {
        [$sandbox, $client] = $this->ownedPair([], ['api_key' => 'fake-sandbox-key']);
        $production = AsaasAccount::factory()->for($sandbox->user)->create(['environment' => 'production', 'api_key' => 'fake-production-key']);
        Http::fake([
            'api-sandbox.asaas.com/*' => Http::response($this->listing([$this->customer()])),
            'api.asaas.com/*' => Http::response($this->listing([$this->customer()])),
        ]);
        $first = $this->postJson($this->path($sandbox->id, $client->id), ['environment' => 'production'])->assertCreated();
        $second = $this->postJson($this->path($production->id, $client->id), ['environment' => 'sandbox'])->assertCreated();
        $this->assertLinked($sandbox, $client);
        $this->assertLinked($production, $client);
        $this->assertNotSame($first->json('data.id'), $second->json('data.id'));
        Http::assertSent(fn (Request $request): bool => $this->isLookup($request, $client)
            && str_starts_with($request->url(), 'https://api-sandbox.asaas.com/') && $request->hasHeader('access_token', 'fake-sandbox-key'));
        Http::assertSent(fn (Request $request): bool => $this->isLookup($request, $client)
            && str_starts_with($request->url(), 'https://api.asaas.com/') && $request->hasHeader('access_token', 'fake-production-key'));
        Http::assertSentCount(2);
    }

    public function test_pending_intent_prevents_client_deletion_and_is_preserved(): void
    {
        [$account, $client] = $this->ownedPair();
        $intent = AsaasCustomer::factory()->for($account, 'account')->for($client)->create()->refresh();
        $before = $intent->getRawOriginal();
        $this->deleteJson('/api/v1/clients/'.$client->id)->assertUnprocessable()->assertJsonValidationErrors('client');
        $this->assertModelExists($client);
        $this->assertSame($before, $intent->fresh()->getRawOriginal());
        Http::assertNothingSent();
    }

    public function test_factory_shares_owner_and_exposes_relations_and_immutable_casts(): void
    {
        $customer = AsaasCustomer::factory()->create();
        $this->assertSame($customer->account->user_id, $customer->client->user_id);
        $this->assertTrue($customer->account->customers->contains($customer));
        $this->assertTrue($customer->client->asaasCustomers->contains($customer));
        $this->assertTrue(Str::isUuid($customer->external_reference));
        $this->assertSame('pending', $customer->status);
        $this->assertNull($customer->linked_at);
        $this->assertNull($customer->creation_started_at);
        $customer->update(['creation_started_at' => now(), 'linked_at' => now(), 'status' => 'linked', 'external_id' => 'cus_factory123']);
        $customer->refresh();
        foreach (['creation_started_at', 'linked_at', 'created_at', 'updated_at'] as $attribute) {
            $this->assertInstanceOf(CarbonImmutable::class, $customer->{$attribute});
        }
        Http::assertNothingSent();
    }

    /** @return array{AsaasAccount, Client} */
    private function ownedPair(array $clientAttributes = [], array $accountAttributes = []): array
    {
        $user = User::factory()->create();
        $account = AsaasAccount::factory()->for($user)->create($accountAttributes);
        $client = Client::factory()->for($user)->create(['name' => 'João da Silva', 'document' => '24971563792', ...$clientAttributes]);
        Sanctum::actingAs($user);

        return [$account, $client];
    }

    private function assertLinked(AsaasAccount $account, Client $client): AsaasCustomer
    {
        $link = AsaasCustomer::query()->where('asaas_account_id', $account->id)->where('client_id', $client->id)->sole();
        $this->assertSame('cus_connection123', $link->external_id);
        $this->assertSame('linked', $link->status);
        $this->assertNotNull($link->linked_at);
        $this->assertTrue($link->account->is($account));
        $this->assertTrue($link->client->is($client));
        $this->assertTrue($account->fresh()->customers->contains($link));
        $this->assertTrue($client->fresh()->asaasCustomers->contains($link));

        return $link;
    }

    private function isLookup(Request $request, Client $client): bool
    {
        $query = [];
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $request->method() === 'GET' && parse_url($request->url(), PHP_URL_PATH) === '/v3/customers'
            && ($query['cpfCnpj'] ?? null) === $client->document && ($query['limit'] ?? null) === '2'
            && ($query['offset'] ?? null) === '0' && $request->body() === '';
    }

    private function path(int $accountId, int $clientId): string
    {
        return '/api/v1/integrations/asaas/accounts/'.$accountId.'/clients/'.$clientId.'/customer';
    }

    private function customer(): array
    {
        return ['id' => 'cus_connection123', 'name' => 'João da Silva', 'cpfCnpj' => '24971563792', 'deleted' => false];
    }

    private function listing(array $customers): array
    {
        return ['object' => 'list', 'hasMore' => false, 'totalCount' => count($customers), 'limit' => 2, 'offset' => 0, 'data' => $customers];
    }
}
