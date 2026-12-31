<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AsaasServiceProviderTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.asaas' => [
            'base_url' => 'https://api-sandbox.asaas.com/v3',
            'api_key' => 'fake-asaas-key',
            'user_agent' => 'ServiceQuotesAPI',
            'connect_timeout' => 5,
            'timeout' => 20,
        ]]);
    }

    public function test_provider_configures_authenticated_json_requests(): void
    {
        Http::fake(['api-sandbox.asaas.com/v3/customers' => Http::response(['id' => 'cus_test'], 201)]);

        $response = Http::asaas()->post('customers', ['name' => 'Cliente teste']);

        $this->assertSame(201, $response->status());
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api-sandbox.asaas.com/v3/customers'
            && $request->method() === 'POST'
            && $request->hasHeader('access_token', 'fake-asaas-key')
            && $request->hasHeader('User-Agent', 'ServiceQuotesAPI')
            && $request->hasHeader('Accept', 'application/json')
            && $request->hasHeader('Content-Type', 'application/json')
            && ! $request->hasHeader('Authorization')
            && $request->data() === ['name' => 'Cliente teste']);
        Http::assertSentCount(1);
    }

    public function test_requests_have_finite_timeouts_and_do_not_follow_redirects(): void
    {
        Http::fake(['api-sandbox.asaas.com/*' => Http::response('', 302, ['Location' => 'https://example.test'])]);
        $request = Http::asaas();

        $this->assertSame(5, $request->getOptions()['connect_timeout']);
        $this->assertSame(20, $request->getOptions()['timeout']);
        $this->assertFalse($request->getOptions()['allow_redirects']);
        $this->assertSame(302, $request->get('customers')->status());
        Http::assertSentCount(1);
    }

    public function test_configuration_is_read_for_each_fresh_request(): void
    {
        Http::fake(['api-sandbox.asaas.com/*' => Http::response([])]);
        $first = Http::asaas();
        config(['services.asaas.api_key' => 'second-fake-key']);
        $second = Http::asaas();
        $this->assertNotSame($first, $second);
        $first->get('customers');
        $second->get('payments');
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('access_token', 'fake-asaas-key'));
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('access_token', 'second-fake-key'));
    }

    public function test_production_origin_is_supported_without_a_real_call(): void
    {
        config(['services.asaas.base_url' => 'https://api.asaas.com/v3']);
        Http::fake(['api.asaas.com/v3/customers' => Http::response([])]);
        Http::asaas()->get('customers');
        Http::assertSentCount(1);
    }

    public function test_missing_credentials_do_not_prevent_application_boot(): void
    {
        config(['services.asaas.api_key' => null]);
        $this->assertTrue($this->app->isBooted());
        $this->expectException(LogicException::class);
        Http::asaas();
    }

    #[DataProvider('invalidConfiguration')]
    public function test_invalid_configuration_is_rejected_without_http(string $key, mixed $value): void
    {
        config(['services.asaas.'.$key => $value]);
        try {
            Http::asaas();
            $this->fail('Expected invalid Asaas configuration.');
        } catch (LogicException $exception) {
            $this->assertStringNotContainsString('fake-asaas-key', $exception->getMessage());
            Http::assertNothingSent();
        }
    }

    public static function invalidConfiguration(): array
    {
        return [
            'untrusted URL' => ['base_url', 'https://example.test/v3'],
            'insecure URL' => ['base_url', 'http://api-sandbox.asaas.com/v3'],
            'URL query' => ['base_url', 'https://api-sandbox.asaas.com/v3?token=test'],
            'missing key' => ['api_key', null],
            'blank key' => ['api_key', ' '],
            'header injection' => ['api_key', "fake-key\r\nX-Test: value"],
            'leading space in key' => ['api_key', ' fake-asaas-key'],
            'trailing space in key' => ['api_key', 'fake-asaas-key '],
            'non-string key' => ['api_key', ['fake-asaas-key']],
            'empty user agent' => ['user_agent', ''],
            'user agent header injection' => ['user_agent', "ServiceQuotesAPI\r\nX-Test: value"],
            'trailing space in user agent' => ['user_agent', 'ServiceQuotesAPI '],
            'zero connection timeout' => ['connect_timeout', 0],
            'non-integer connection timeout' => ['connect_timeout', '5'],
            'negative total timeout' => ['timeout', -1],
            'non-integer timeout' => ['timeout', '20'],
            'total timeout below connection' => ['timeout', 4],
        ];
    }

    public function test_connection_failures_are_not_retried(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;

            return Http::failedConnection();
        });
        try {
            Http::asaas()->post('payments', ['externalReference' => 'test-only']);
            $this->fail('Expected connection failure.');
        } catch (ConnectionException) {
            $this->assertSame(1, $attempts);
        }
    }
}
