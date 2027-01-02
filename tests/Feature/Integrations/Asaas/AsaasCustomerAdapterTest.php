<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Adapters\AsaasCustomerAdapter;
use App\Integrations\Asaas\Customer\Contracts\CustomerGatewayContract;
use App\Integrations\Asaas\Exceptions\AsaasRequestException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AsaasCustomerAdapterTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.asaas' => [
            'base_url' => 'https://api-sandbox.asaas.com/v3', 'api_key' => 'fake-asaas-key',
            'user_agent' => 'ServiceQuotesAPI', 'connect_timeout' => 5, 'timeout' => 20,
        ]]);
    }

    public function test_create_translates_input_and_returns_only_internal_fields(): void
    {
        Http::fake(['api-sandbox.asaas.com/v3/customers' => Http::response($this->customer())]);
        $this->assertInstanceOf(AsaasCustomerAdapter::class, $this->gateway());
        $result = $this->gateway()->create([
            ...$this->input(), 'email' => 'client@example.test', 'phone' => '41999991234',
            'address' => 'Rua teste', 'address_number' => '123', 'district' => 'Centro',
            'postal_code' => '80000000', 'access_token' => 'not-forwarded',
        ]);
        $this->assertSame([
            'external_id' => 'cus_test123', 'name' => 'Cliente teste', 'document' => '24971563792',
            'email' => 'client@example.test', 'phone' => '41999991234',
            'external_reference' => 'client-test-123', 'deleted' => false,
        ], $result);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api-sandbox.asaas.com/v3/customers'
            && $request->hasHeader('access_token', 'fake-asaas-key')
            && $request->data() === [
                'name' => 'Cliente teste', 'cpfCnpj' => '24971563792', 'externalReference' => 'client-test-123',
                'notificationDisabled' => true, 'email' => 'client@example.test', 'address' => 'Rua teste',
                'addressNumber' => '123', 'province' => 'Centro', 'postalCode' => '80000000', 'mobilePhone' => '41999991234',
            ]);
        Http::assertSentCount(1);
    }

    public function test_landline_and_explicit_notification_setting_are_preserved(): void
    {
        Http::fake(['api-sandbox.asaas.com/*' => Http::response($this->customer())]);
        $this->gateway()->create([...$this->input(), 'phone' => '4133331234', 'notification_disabled' => false]);
        Http::assertSent(fn (Request $request): bool => $request['phone'] === '4133331234'
            && ! isset($request['mobilePhone']) && $request['notificationDisabled'] === false);
    }

    public function test_company_customer_can_be_created_without_optional_contact_fields(): void
    {
        Http::fake(['api-sandbox.asaas.com/*' => Http::response([
            'id' => 'cus_company123', 'name' => 'Empresa teste', 'cpfCnpj' => '11222333000181', 'deleted' => false,
        ])]);
        $customer = $this->gateway()->create([
            'name' => 'Empresa teste', 'document' => '11222333000181', 'external_reference' => 'company-test-123',
        ]);
        $this->assertSame('11222333000181', $customer['document']);
        $this->assertNull($customer['email']);
        $this->assertNull($customer['phone']);
        Http::assertSent(fn (Request $request): bool => $request->data() === [
            'name' => 'Empresa teste', 'cpfCnpj' => '11222333000181',
            'externalReference' => 'company-test-123', 'notificationDisabled' => true,
        ]);
    }

    public function test_find_normalizes_optional_fields_and_preserves_deleted_state(): void
    {
        Http::fake(['api-sandbox.asaas.com/v3/customers/cus_test123' => Http::response([
            ...$this->customer(), 'deleted' => true, 'email' => '', 'mobilePhone' => null,
            'phone' => '4133331234', 'externalReference' => null,
        ])]);
        $customer = $this->gateway()->find('cus_test123');
        $this->assertTrue($customer['deleted']);
        $this->assertNull($customer['email']);
        $this->assertNull($customer['external_reference']);
        $this->assertSame('4133331234', $customer['phone']);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && $request->data() === []);
        Http::assertSentCount(1);
    }

    public function test_only_lookup_not_found_returns_null(): void
    {
        Http::fake(['api-sandbox.asaas.com/*' => Http::response([], 404)]);
        $this->assertNull($this->gateway()->find('cus_test123'));
        $this->expectException(AsaasRequestException::class);
        $this->gateway()->create($this->input());
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_input_is_rejected_without_network(array $changes): void
    {
        try {
            $this->gateway()->create([...$this->input(), ...$changes]);
            $this->fail('Expected invalid input.');
        } catch (InvalidArgumentException) {
            Http::assertNothingSent();
        }
    }

    public static function invalidInputs(): array
    {
        return [
            [['name' => ' ']], [['document' => null]], [['document' => '123']], [['external_reference' => '']],
            [['email' => 'invalid']], [['phone' => '+5541999991234']], [['postal_code' => '1']],
            [['notification_disabled' => 'false']],
        ];
    }

    #[DataProvider('invalidIds')]
    public function test_invalid_id_is_rejected_without_network(string $id): void
    {
        try {
            $this->gateway()->find($id);
            $this->fail('Expected invalid ID.');
        } catch (InvalidArgumentException) {
            Http::assertNothingSent();
        }
    }

    public static function invalidIds(): array
    {
        return [[''], ['../payments'], ['cus_test?token=x'], ['https://example.test'], ['pay_test']];
    }

    #[DataProvider('httpFailures')]
    public function test_http_failures_are_classified_without_leaks_or_retry(int $status, string $category, bool $unknown): void
    {
        Http::fake(['api-sandbox.asaas.com/*' => Http::response([
            'errors' => [['code' => 'invalid_document', 'description' => 'fake-asaas-key']],
        ], $status)]);
        try {
            $this->gateway()->create($this->input());
            $this->fail('Expected provider failure.');
        } catch (AsaasRequestException $exception) {
            $this->assertSame('create_customer', $exception->operation);
            $this->assertSame($status, $exception->httpStatus);
            $this->assertSame($category, $exception->category);
            $this->assertSame($unknown, $exception->outcomeUnknown);
            $this->assertSame(['invalid_document'], $exception->providerErrorCodes);
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('fake-asaas-key', $exception->getMessage());
            Http::assertSentCount(1);
        }
    }

    public static function httpFailures(): array
    {
        return [
            [400, 'rejected', false], [401, 'authentication', false], [403, 'authentication', false],
            [408, 'timeout', true], [429, 'rate_limited', false], [500, 'unavailable', true],
            [504, 'timeout', true], [302, 'unexpected_status', true],
        ];
    }

    public function test_rate_limit_keeps_only_codes_and_retry_after(): void
    {
        Http::fake(['api-sandbox.asaas.com/*' => Http::response([
            'errors' => [['code' => 'rate_limit', 'description' => 'secret'], ['code' => 'rate_limit'],
                ['code' => 'invalid_cpfCnpj'], ['code' => 'unsafe secret!'], 'invalid'],
        ], 429, ['Retry-After' => '30'])]);
        try {
            $this->gateway()->find('cus_test123');
            $this->fail('Expected rate limit.');
        } catch (AsaasRequestException $exception) {
            $this->assertSame(['rate_limit', 'invalid_cpfCnpj'], $exception->providerErrorCodes);
            $this->assertSame(30, $exception->retryAfter);
            $this->assertFalse($exception->outcomeUnknown);
        }
    }

    public function test_lost_connection_marks_creation_uncertain_without_retry(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;

            return Http::failedConnection();
        });
        foreach (['create', 'find'] as $operation) {
            try {
                $invokeOperation = function () use ($operation): void {
                    if ($operation === 'create') {
                        $this->gateway()->create($this->input());

                        return;
                    }

                    $this->gateway()->find('cus_test123');
                };
                $invokeOperation();
                $this->fail('Expected connection failure.');
            } catch (AsaasRequestException $exception) {
                $this->assertSame('connection', $exception->category);
                $this->assertSame($operation === 'create', $exception->outcomeUnknown);
                $this->assertNull($exception->httpStatus);
                $this->assertNull($exception->getPrevious());
            }
        }
        $this->assertSame(2, $attempts);
    }

    #[DataProvider('malformedResponses')]
    public function test_malformed_success_is_rejected(mixed $body): void
    {
        Http::fake(['api-sandbox.asaas.com/*' => Http::response($body)]);
        try {
            $this->gateway()->create($this->input());
            $this->fail('Expected invalid response.');
        } catch (AsaasRequestException $exception) {
            $this->assertSame('invalid_response', $exception->category);
            $this->assertTrue($exception->outcomeUnknown);
            Http::assertSentCount(1);
        }
    }

    public static function malformedResponses(): array
    {
        $valid = ['id' => 'cus_test123', 'name' => 'Cliente teste', 'cpfCnpj' => '24971563792', 'deleted' => false];

        return [
            ['<html>unavailable</html>'], [[]], [[$valid]], [[...$valid, 'name' => null]],
            [[...$valid, 'id' => 123]], [[...$valid, 'cpfCnpj' => 'x']],
            [[...$valid, 'deleted' => 'false']], [[...$valid, 'email' => []]],
            [[...$valid, 'name' => ' ']], [[...$valid, 'deleted' => null]],
            [[...$valid, 'phone' => 4133331234]], [[...$valid, 'mobilePhone' => false]],
            [[...$valid, 'externalReference' => ['invalid']]],
        ];
    }

    public function test_lookup_rejects_different_customer_id(): void
    {
        Http::fake(['api-sandbox.asaas.com/*' => Http::response($this->customer())]);
        $this->expectException(AsaasRequestException::class);
        $this->gateway()->find('cus_other');
    }

    private function gateway(): CustomerGatewayContract
    {
        return $this->app->makeWith(CustomerGatewayContract::class, ['account' => new AsaasAccount([
            'api_key' => 'fake-asaas-key',
            'environment' => 'sandbox',
        ])]);
    }

    /** @return array{name: string, document: string, external_reference: string} */
    private function input(): array
    {
        return ['name' => 'Cliente teste', 'document' => '24971563792', 'external_reference' => 'client-test-123'];
    }

    /** @return array<string, mixed> */
    private function customer(): array
    {
        return [
            'object' => 'customer', 'id' => 'cus_test123', 'name' => 'Cliente teste', 'cpfCnpj' => '24971563792',
            'email' => 'client@example.test', 'mobilePhone' => '41999991234', 'phone' => null,
            'externalReference' => 'client-test-123', 'deleted' => false, 'observations' => 'Not exposed',
        ];
    }
}
