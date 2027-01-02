<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use App\Integrations\Asaas\Account\Adapters\AsaasAccountAdapter;
use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Adapters\AsaasCustomerAdapter;
use App\Integrations\Asaas\Customer\Contracts\CustomerGatewayContract;
use App\Integrations\Asaas\Exceptions\AsaasRequestException;
use App\Integrations\Asaas\Services\AsaasClientFactory;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AsaasMultiAccountTransportTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['services.asaas' => [
            'base_url' => 'https://api-sandbox.asaas.com/v3', 'api_key' => 'fake-global-key',
            'user_agent' => 'ServiceQuotesAPI', 'connect_timeout' => 5, 'timeout' => 20,
        ]]);
    }

    public function test_explicit_macro_requests_are_isolated_from_each_other_and_legacy_configuration(): void
    {
        $this->fakeCustomerLookups();
        $settings = config('services.asaas');
        $first = Http::asaas('fake-account-a-key', 'sandbox');
        $second = Http::asaas('fake-account-b-key', 'production');
        $legacy = Http::asaas();

        $this->assertNotSame($first, $second);
        $first->get('customers/cus_a');
        $second->get('customers/cus_b');
        $first->get('customers/cus_aagain');
        $legacy->get('customers/cus_legacy');

        $this->assertTransport('https://api-sandbox.asaas.com/v3/customers/cus_a', 'fake-account-a-key');
        $this->assertTransport('https://api.asaas.com/v3/customers/cus_b', 'fake-account-b-key');
        $this->assertTransport('https://api-sandbox.asaas.com/v3/customers/cus_aagain', 'fake-account-a-key');
        $this->assertTransport('https://api-sandbox.asaas.com/v3/customers/cus_legacy', 'fake-global-key');
        $this->assertSame($settings, config('services.asaas'));
        Http::assertSentCount(4);
    }

    public function test_factory_creates_independent_requests_with_explicit_credentials(): void
    {
        $this->fakeCustomerLookups();
        $factory = $this->app->make(AsaasClientFactory::class);
        $first = $factory->make('fake-account-a-key', 'sandbox');
        $second = $factory->make('fake-account-b-key', 'production');

        $this->assertInstanceOf(PendingRequest::class, $first);
        $this->assertNotSame($first, $second);
        $second->get('customers/cus_b');
        $first->get('customers/cus_a');
        $second->get('customers/cus_bagain');

        $this->assertTransport('https://api-sandbox.asaas.com/v3/customers/cus_a', 'fake-account-a-key');
        $this->assertTransport('https://api.asaas.com/v3/customers/cus_b', 'fake-account-b-key');
        $this->assertTransport('https://api.asaas.com/v3/customers/cus_bagain', 'fake-account-b-key');
        $this->assertSame('fake-global-key', config('services.asaas.api_key'));
        Http::assertSentCount(3);
    }

    public function test_customer_gateways_use_their_accounts_without_persistence_or_global_contamination(): void
    {
        $this->fakeCustomerLookups();
        $factory = $this->app->make(AsaasClientFactory::class);
        $first = $factory->customer($this->account('fake-account-a-key', 'sandbox'));
        $second = $factory->customer($this->account('fake-account-b-key', 'production'));

        $this->assertInstanceOf(CustomerGatewayContract::class, $first);
        $this->assertNotSame($first, $second);
        $this->assertNull($first->find('cus_a'));
        $this->assertNull($second->find('cus_b'));
        $this->assertNull($first->find('cus_aagain'));

        $this->assertTransport('https://api-sandbox.asaas.com/v3/customers/cus_a', 'fake-account-a-key');
        $this->assertTransport('https://api.asaas.com/v3/customers/cus_b', 'fake-account-b-key');
        $this->assertTransport('https://api-sandbox.asaas.com/v3/customers/cus_aagain', 'fake-account-a-key');
        $this->assertSame('fake-global-key', config('services.asaas.api_key'));
        Http::assertSentCount(3);
    }

    public function test_customer_contract_requires_an_explicit_account_without_global_fallback(): void
    {
        $this->expectException(LogicException::class);
        $this->app->make(CustomerGatewayContract::class);
    }

    public function test_explicit_transports_work_without_a_default_api_key(): void
    {
        config(['services.asaas.api_key' => null]);
        $this->fakeCustomerLookups();

        $this->assertTrue($this->app->isBooted());
        Http::asaas('fake-account-a-key', 'production')->get('customers/cus_macro');
        $factory = $this->app->make(AsaasClientFactory::class);
        $request = $factory->make('fake-account-a-key', 'production');
        $this->assertNull((new AsaasCustomerAdapter($request))->find('cus_injected'));
        $this->assertNull($factory->customer($this->account('fake-account-a-key', 'production'))->find('cus_account'));

        foreach (['cus_macro', 'cus_injected', 'cus_account'] as $id) {
            $this->assertTransport('https://api.asaas.com/v3/customers/'.$id, 'fake-account-a-key');
        }
        $this->assertNull(config('services.asaas.api_key'));
        Http::assertSentCount(3);
    }

    #[DataProvider('invalidEnvironments')]
    public function test_invalid_environment_fails_safely_without_http(string $environment): void
    {
        Http::fake();
        $factory = $this->app->make(AsaasClientFactory::class);
        $operations = [
            fn () => Http::asaas('fake-account-a-key', $environment)->get('customers'),
            fn () => $factory->make('fake-account-a-key', $environment)->get('customers'),
            fn () => $factory->customer($this->account('fake-account-a-key', $environment))->find('cus_a'),
            fn () => $this->app->make(AsaasAccountAdapter::class)->identify('fake-account-a-key', $environment),
        ];

        foreach ($operations as $operation) {
            try {
                $operation();
                $this->fail('Expected invalid environment to be rejected.');
            } catch (LogicException $exception) {
                $this->assertStringNotContainsString('fake-account-a-key', $exception->getMessage());
                $this->assertNull($exception->getPrevious());
            }
        }
        Http::assertNothingSent();
    }

    public static function invalidEnvironments(): array
    {
        return [
            'empty' => [''], 'unknown' => ['staging'],
            'URL' => ['https://example.test/v3'], 'wrong case' => ['Production'],
            'whitespace' => [' sandbox '],
        ];
    }

    #[DataProvider('disconnectedAccounts')]
    public function test_disconnected_account_never_falls_back_to_the_global_key(?string $apiKey, bool $disconnected): void
    {
        Http::fake();
        $account = $this->account($apiKey, 'sandbox');
        if ($disconnected) {
            $account->disconnected_at = now();
        }

        try {
            $this->app->make(AsaasClientFactory::class)
                ->customer($account)->find('cus_disconnected');
            $this->fail('Expected a disconnected account to be rejected.');
        } catch (LogicException $exception) {
            $this->assertStringNotContainsString('fake-global-key', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }

        Http::assertNothingSent();
    }

    public static function disconnectedAccounts(): array
    {
        return [
            'missing key' => [null, false],
            'empty key' => ['', false],
            'blank key' => [' ', false],
            'disconnected with retained key' => ['fake-account-a-key', true],
        ];
    }

    #[DataProvider('environments')]
    public function test_identify_returns_only_string_account_fields_using_explicit_credentials(string $environment, string $origin): void
    {
        config(['services.asaas.api_key' => null]);
        Http::fake([$origin.'/v3/myAccount/accountNumber' => Http::response([
            'agency' => '0001', 'account' => '00012345', 'accountDigit' => '0',
            'access_token' => 'fake-provider-secret', 'unrelated' => 'discard',
        ])]);

        $result = $this->app->make(AsaasAccountAdapter::class)->identify('fake-account-a-key', $environment);

        $this->assertSame(['agency' => '0001', 'account' => '00012345', 'account_digit' => '0'], $result);
        $this->assertTransport($origin.'/v3/myAccount/accountNumber', 'fake-account-a-key');
        Http::assertSentCount(1);
    }

    public static function environments(): array
    {
        return [
            'sandbox' => ['sandbox', 'https://api-sandbox.asaas.com'],
            'production' => ['production', 'https://api.asaas.com'],
        ];
    }

    #[DataProvider('invalidAccountResponses')]
    public function test_identify_rejects_invalid_shapes_without_retry_or_secrets(mixed $payload): void
    {
        Http::fake(['api-sandbox.asaas.com/v3/myAccount/accountNumber' => Http::response($payload)]);

        try {
            $this->app->make(AsaasAccountAdapter::class)->identify('fake-account-a-key', 'sandbox');
            $this->fail('Expected invalid account response.');
        } catch (AsaasRequestException $exception) {
            $this->assertSame('invalid_response', $exception->category);
            $this->assertSame(200, $exception->httpStatus);
            $this->assertSafeFailure($exception);
        }
        Http::assertSentCount(1);
    }

    public static function invalidAccountResponses(): array
    {
        $valid = ['agency' => '0001', 'account' => '00012345', 'accountDigit' => '0'];

        return [
            'empty' => [[]], 'list' => [[$valid]],
            'non JSON' => ['fake-account-a-key fake-provider-secret'],
            'missing agency' => [['account' => '12345', 'accountDigit' => '0']],
            'missing account' => [['agency' => '0001', 'accountDigit' => '0']],
            'missing digit' => [['agency' => '0001', 'account' => '12345']],
            'null agency' => [[...$valid, 'agency' => null]],
            'numeric account' => [[...$valid, 'account' => 12345]],
            'array digit' => [[...$valid, 'accountDigit' => ['0']]],
            'blank account' => [[...$valid, 'account' => '']],
        ];
    }

    public function test_identify_sanitizes_unauthorized_response_without_retry(): void
    {
        Http::fake(['api-sandbox.asaas.com/v3/myAccount/accountNumber' => Http::response([
            'errors' => [['code' => 'invalid_access_token', 'description' => 'fake-account-a-key fake-provider-secret']],
        ], 401)]);

        try {
            $this->app->make(AsaasAccountAdapter::class)->identify('fake-account-a-key', 'sandbox');
            $this->fail('Expected authentication failure.');
        } catch (AsaasRequestException $exception) {
            $this->assertSame('authentication', $exception->category);
            $this->assertSame(401, $exception->httpStatus);
            $this->assertSafeFailure($exception);
        }
        Http::assertSentCount(1);
    }

    public function test_identify_sanitizes_connection_timeout_without_retry(): void
    {
        $attempts = 0;
        Http::fake(function (Request $request) use (&$attempts): never {
            $attempts++;
            $this->assertSame('https://api-sandbox.asaas.com/v3/myAccount/accountNumber', $request->url());
            $this->assertTrue($request->hasHeader('access_token', 'fake-account-a-key'));

            throw new ConnectionException('cURL error 28: fake-account-a-key fake-provider-secret');
        });

        try {
            $this->app->make(AsaasAccountAdapter::class)->identify('fake-account-a-key', 'sandbox');
            $this->fail('Expected connection timeout.');
        } catch (AsaasRequestException $exception) {
            $this->assertSame('connection', $exception->category);
            $this->assertNull($exception->httpStatus);
            $this->assertSafeFailure($exception);
        }
        $this->assertSame(1, $attempts);
    }

    private function account(?string $apiKey, string $environment): AsaasAccount
    {
        $account = new AsaasAccount;
        $account->api_key = $apiKey;
        $account->environment = $environment;

        $this->assertFalse($account->exists);

        return $account;
    }

    private function fakeCustomerLookups(): void
    {
        Http::fake([
            'api-sandbox.asaas.com/v3/customers/*' => Http::response([], 404),
            'api.asaas.com/v3/customers/*' => Http::response([], 404),
        ]);
    }

    private function assertTransport(string $url, string $apiKey): void
    {
        Http::assertSent(fn (Request $request): bool => $request->url() === $url
            && $request->method() === 'GET'
            && $request->header('access_token') === [$apiKey]
            && ! $request->hasHeader('Authorization')
            && $request->data() === []);
    }

    private function assertSafeFailure(AsaasRequestException $exception): void
    {
        $this->assertSame('identify_account', $exception->operation);
        $this->assertNull($exception->getPrevious());
        $this->assertFalse($exception->outcomeUnknown);
        $publicFields = json_encode(get_object_vars($exception), JSON_THROW_ON_ERROR);

        foreach (['fake-account-a-key', 'fake-provider-secret', 'fake-global-key'] as $secret) {
            $this->assertStringNotContainsString($secret, $exception->getMessage());
            $this->assertStringNotContainsString($secret, $publicFields);
        }
    }
}
