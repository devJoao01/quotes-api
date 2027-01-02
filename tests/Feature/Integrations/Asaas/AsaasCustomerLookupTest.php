<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Modules\Auth\Models\User;
use App\Modules\Clients\Models\Client;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AsaasCustomerLookupTest extends TestCase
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
            throw new LogicException('Asaas lookup tests require PostgreSQL in the testing environment.');
        }
        $this->beginConfiguredDatabaseTransaction();
    }

    public function test_authentication_is_required(): void
    {
        $this->getJson($this->path(1, 1))->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_lookup_uses_owned_client_document_and_selected_account_without_writing_records(): void
    {
        $user = User::factory()->create();
        $account = AsaasAccount::factory()->for($user)->create(['api_key' => 'fake-owner-key']);
        $client = Client::factory()->for($user)->create(['document' => '24971563792']);
        $accountBefore = $account->fresh()->getRawOriginal();
        $clientBefore = $client->fresh()->getRawOriginal();
        $clientCount = Client::query()->count();
        Sanctum::actingAs($user);
        Http::fake(['api-sandbox.asaas.com/*' => Http::response($this->listing())]);

        $response = $this->getJson($this->path($account->id, $client->id).'?document=11222333000181&environment=production')
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.client_id', $client->id)
            ->assertJsonPath('data.asaas_account_id', $account->id)
            ->assertJsonPath('data.status', 'found')
            ->assertJsonPath('data.customer.external_id', 'cus_lookup123');

        $this->assertSame(['client_id', 'asaas_account_id', 'status', 'customer'], array_keys($response->json('data')));
        $this->assertSame(['external_id', 'name', 'document', 'email', 'phone', 'external_reference', 'deleted'], array_keys($response->json('data.customer')));
        $this->assertStringNotContainsString('fake-owner-key', $response->getContent());
        $this->assertStringNotContainsString('not-exposed', $response->getContent());
        $this->assertSame($accountBefore, $account->fresh()->getRawOriginal());
        $this->assertSame($clientBefore, $client->fresh()->getRawOriginal());
        $this->assertSame($clientCount, Client::query()->count());
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->hasHeader('access_token', 'fake-owner-key')
            && $request['cpfCnpj'] === '24971563792' && $request->body() === '');
        Http::assertSentCount(1);
    }

    public function test_foreign_and_unowned_clients_or_accounts_are_hidden_before_document_validation(): void
    {
        $user = User::factory()->create();
        $ownedAccount = AsaasAccount::factory()->for($user)->create();
        $ownedClient = Client::factory()->for($user)->create();
        $foreignAccount = AsaasAccount::factory()->create();
        $foreignClient = Client::factory()->create(['document' => null]);
        $unownedClient = Client::factory()->create(['user_id' => null, 'document' => null]);
        Sanctum::actingAs($user);

        $this->getJson($this->path($foreignAccount->id, $ownedClient->id))->assertNotFound();
        $this->getJson($this->path($ownedAccount->id, $foreignClient->id))->assertNotFound();
        $this->getJson($this->path($ownedAccount->id, $unownedClient->id))->assertNotFound();
        $this->getJson($this->path($foreignAccount->id, $foreignClient->id))->assertNotFound();
        $this->getJson($this->path($ownedAccount->id, 999999999))->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_client_without_document_is_not_looked_up_by_name_or_email(): void
    {
        $user = User::factory()->create();
        $account = AsaasAccount::factory()->for($user)->create();
        $client = Client::factory()->for($user)->create(['document' => null]);
        Sanctum::actingAs($user);

        $this->getJson($this->path($account->id, $client->id))->assertUnprocessable()->assertJsonValidationErrors('document');
        Http::assertNothingSent();
    }

    public function test_disconnected_account_never_falls_back_to_global_key(): void
    {
        $user = User::factory()->create();
        $account = AsaasAccount::factory()->for($user)->create(['disconnected_at' => now(), 'api_key' => null]);
        $client = Client::factory()->for($user)->create();
        Sanctum::actingAs($user);

        $this->getJson($this->path($account->id, $client->id))->assertUnprocessable()->assertJsonValidationErrors('asaas_account');
        Http::assertNothingSent();
    }

    public function test_no_match_and_duplicates_are_not_reported_as_a_selected_customer(): void
    {
        $user = User::factory()->create();
        $account = AsaasAccount::factory()->for($user)->create();
        $client = Client::factory()->for($user)->create(['document' => '24971563792']);
        Sanctum::actingAs($user);
        $duplicate = $this->listing();
        $duplicate['data'][] = [...$duplicate['data'][0], 'id' => 'cus_duplicate456'];
        $duplicate['totalCount'] = 2;
        Http::fakeSequence()->push(['object' => 'list', 'hasMore' => false, 'totalCount' => 0, 'limit' => 2, 'offset' => 0, 'data' => []])
            ->push($duplicate);

        $this->getJson($this->path($account->id, $client->id))->assertOk()->assertJsonPath('data.status', 'not_found')->assertJsonPath('data.customer', null);
        $this->getJson($this->path($account->id, $client->id))->assertOk()->assertJsonPath('data.status', 'ambiguous')->assertJsonPath('data.customer', null);
        Http::assertSentCount(2);
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
    }

    public function test_sandbox_and_production_use_distinct_account_keys_and_hosts(): void
    {
        $user = User::factory()->create();
        $sandbox = AsaasAccount::factory()->for($user)->create(['api_key' => 'fake-sandbox-key']);
        $production = AsaasAccount::factory()->for($user)->create(['environment' => 'production', 'api_key' => 'fake-production-key']);
        $client = Client::factory()->for($user)->create(['document' => '24971563792']);
        Sanctum::actingAs($user);
        Http::fake(['api-sandbox.asaas.com/*' => Http::response($this->listing()), 'api.asaas.com/*' => Http::response($this->listing())]);

        $this->getJson($this->path($sandbox->id, $client->id))->assertOk();
        $this->getJson($this->path($production->id, $client->id))->assertOk();
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://api-sandbox.asaas.com/') && $request->hasHeader('access_token', 'fake-sandbox-key'));
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://api.asaas.com/') && $request->hasHeader('access_token', 'fake-production-key'));
        Http::assertSentCount(2);
    }

    #[DataProvider('remoteFailures')]
    public function test_remote_errors_are_sanitized_and_never_become_not_found(int $remoteStatus, int $localStatus): void
    {
        $user = User::factory()->create();
        $account = AsaasAccount::factory()->for($user)->create();
        $client = Client::factory()->for($user)->create();
        Sanctum::actingAs($user);
        Http::fake(['*' => Http::response(['errors' => [['code' => 'error', 'description' => 'private-provider-description']]], $remoteStatus)]);

        $response = $this->getJson($this->path($account->id, $client->id))->assertStatus($localStatus)
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString('private-provider-description', $response->getContent());
        $this->assertStringNotContainsString('fake-asaas-account-key', $response->getContent());
        $response->assertJsonMissingPath('data.status');
        Http::assertSentCount(1);
    }

    public static function remoteFailures(): array
    {
        return [[401, 422], [403, 422], [404, 503], [429, 503], [500, 503]];
    }

    private function path(int $accountId, int $clientId): string
    {
        return '/api/v1/integrations/asaas/accounts/'.$accountId.'/clients/'.$clientId.'/customer';
    }

    private function listing(): array
    {
        return [
            'object' => 'list', 'hasMore' => false, 'totalCount' => 1, 'limit' => 2, 'offset' => 0,
            'data' => [[
                'id' => 'cus_lookup123', 'name' => 'João da Silva', 'cpfCnpj' => '24971563792',
                'deleted' => false, 'observations' => 'not-exposed',
            ]],
        ];
    }
}
