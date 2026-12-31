<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Customer\Contracts\CustomerGatewayContract;
use App\Integrations\Asaas\Exceptions\AsaasRequestException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AsaasCustomerDocumentLookupTest extends TestCase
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

    public function test_lookup_sends_document_only_in_query_and_returns_normalized_customer(): void
    {
        Http::fake(['api-sandbox.asaas.com/v3/customers*' => Http::response(self::listing([self::customer()]))]);

        $this->assertSame([
            'status' => 'found',
            'customer' => [
                'external_id' => 'cus_test123', 'name' => 'Cliente teste', 'document' => '24971563792',
                'email' => 'client@example.test', 'phone' => '41999991234',
                'external_reference' => 'client-test-123', 'deleted' => false,
            ],
        ], $this->gateway()->findByDocument('24971563792'));

        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $request->method() === 'GET'
                && strtok($request->url(), '?') === 'https://api-sandbox.asaas.com/v3/customers'
                && count($query) === 3
                && ($query['cpfCnpj'] ?? null) === '24971563792'
                && ($query['limit'] ?? null) === '2'
                && ($query['offset'] ?? null) === '0'
                && $request->body() === ''
                && $request->hasHeader('access_token', 'fake-asaas-key');
        });
        Http::assertSentCount(1);
    }

    #[DataProvider('lookupOutcomes')]
    public function test_lookup_returns_no_customer_when_missing_or_ambiguous(array $body, string $status): void
    {
        Http::fake(['api-sandbox.asaas.com/v3/customers*' => Http::response($body)]);

        $this->assertSame(['status' => $status, 'customer' => null], $this->gateway()->findByDocument('24971563792'));
        Http::assertSentCount(1);
    }

    public static function lookupOutcomes(): array
    {
        $customer = self::customer();
        $twoCustomers = [$customer, [...$customer, 'id' => 'cus_other123']];

        return [
            'empty confirmed list' => [self::listing([]), 'not_found'],
            'two exact active matches never select first' => [self::listing($twoCustomers), 'ambiguous'],
            'one visible match with next page' => [[...self::listing([$customer], 2, true), 'limit' => 1], 'ambiguous'],
            'multiple matches and next page' => [self::listing($twoCustomers, 3, true), 'ambiguous'],
        ];
    }

    #[DataProvider('malformedLists')]
    public function test_malformed_list_throws_safe_exception(array|string $body): void
    {
        Http::fake(['api-sandbox.asaas.com/v3/customers*' => Http::response($body)]);

        try {
            $this->gateway()->findByDocument('24971563792');
            $this->fail('Expected invalid list response.');
        } catch (AsaasRequestException $exception) {
            $this->assertSafeFailure($exception, 'invalid_response', 200);
            Http::assertSentCount(1);
        }
    }

    public static function malformedLists(): array
    {
        $customer = self::customer();
        $valid = self::listing([$customer]);
        $cases = [
            'html instead of json' => ['<html>fake-asaas-key</html>'],
            'missing envelope' => [[]],
            'bare customer list' => [[$customer]],
            'missing data' => [array_diff_key($valid, ['data' => true])],
            'missing total' => [array_diff_key($valid, ['totalCount' => true])],
            'missing has more' => [array_diff_key($valid, ['hasMore' => true])],
            'different document' => [self::listing([[...$customer, 'cpfCnpj' => '11222333000181']])],
            'deleted customer' => [self::listing([[...$customer, 'deleted' => true]])],
            'customer is not an object' => [self::listing(['fake-asaas-key'])],
            'missing customer id' => [self::listing([array_diff_key($customer, ['id' => true])])],
            'invalid optional field' => [self::listing([[...$customer, 'email' => []]])],
            'one row but total zero' => [self::listing([$customer], 0)],
            'two rows but total one' => [self::listing([$customer, [...$customer, 'id' => 'cus_other123']], 1)],
            'empty data with positive total' => [self::listing([], 1)],
            'empty data with next page' => [self::listing([], 0, true)],
            'missing next page flag' => [self::listing([$customer], 2)],
            'next page flag disagrees with total' => [self::listing([$customer], 1, true)],
            'invalid second row must not be ignored' => [self::listing([$customer, [...$customer, 'cpfCnpj' => '11222333000181']])],
            'deleted second row must not be ignored' => [self::listing([$customer, [...$customer, 'deleted' => true]])],
        ];
        foreach ([null, false, 'invalid', $customer, [1 => $customer]] as $index => $data) {
            $cases['data is not a list '.$index] = [[...$valid, 'data' => $data]];
        }
        foreach ([null, 0, 1, 'false', 'true', []] as $index => $hasMore) {
            $cases['invalid has more '.$index] = [[...$valid, 'hasMore' => $hasMore]];
        }
        foreach ([null, true, false, -1, 1.5, '1', []] as $index => $total) {
            $cases['invalid total '.$index] = [[...$valid, 'totalCount' => $total]];
        }
        foreach ([null, 0, 1, 'false', []] as $index => $deleted) {
            $cases['invalid deleted '.$index] = [self::listing([[...$customer, 'deleted' => $deleted]])];
        }

        return $cases;
    }

    #[DataProvider('httpFailures')]
    public function test_http_failure_is_safe_and_never_retried(int $status, string $category): void
    {
        Http::fake(['api-sandbox.asaas.com/v3/customers*' => Http::response([
            'errors' => [['code' => 'lookup_failed', 'description' => 'fake-asaas-key 24971563792 client@example.test']],
        ], $status)]);

        try {
            $this->gateway()->findByDocument('24971563792');
            $this->fail('Expected provider failure, including list HTTP 404.');
        } catch (AsaasRequestException $exception) {
            $this->assertSafeFailure($exception, $category, $status);
            $this->assertSame(['lookup_failed'], $exception->providerErrorCodes);
            Http::assertSentCount(1);
        }
    }

    public static function httpFailures(): array
    {
        return [
            'list 404 is not an empty list' => [404, 'rejected'],
            'unauthorized' => [401, 'authentication'],
            'rate limited' => [429, 'rate_limited'],
            'server failure' => [500, 'unavailable'],
        ];
    }

    public function test_connection_failure_is_safe_and_never_retried(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;

            return Http::failedConnection('fake-asaas-key 24971563792 client@example.test');
        });

        try {
            $this->gateway()->findByDocument('24971563792');
            $this->fail('Expected connection failure.');
        } catch (AsaasRequestException $exception) {
            $this->assertSafeFailure($exception, 'connection', null);
            $this->assertSame([], $exception->providerErrorCodes);
            $this->assertSame(1, $attempts);
        }
    }

    private function assertSafeFailure(AsaasRequestException $exception, string $category, ?int $status): void
    {
        $this->assertSame('find_customer_by_document', $exception->operation);
        $this->assertSame($category, $exception->category);
        $this->assertSame($status, $exception->httpStatus);
        $this->assertFalse($exception->outcomeUnknown);
        $this->assertNull($exception->getPrevious());
        foreach (['fake-asaas-key', '24971563792', 'client@example.test', 'cus_test123'] as $sensitiveValue) {
            $this->assertStringNotContainsString($sensitiveValue, $exception->getMessage());
        }
    }

    private function gateway(): CustomerGatewayContract
    {
        $account = AsaasAccount::factory()->make([
            'user_id' => 1, 'api_key' => 'fake-asaas-key', 'environment' => 'sandbox',
        ]);
        $this->assertFalse($account->exists);

        return $this->app->makeWith(CustomerGatewayContract::class, ['account' => $account]);
    }

    /** @return array<string, mixed> */
    private static function customer(): array
    {
        return [
            'object' => 'customer', 'id' => 'cus_test123', 'name' => 'Cliente teste', 'cpfCnpj' => '24971563792',
            'email' => 'client@example.test', 'mobilePhone' => '41999991234', 'phone' => null,
            'externalReference' => 'client-test-123', 'deleted' => false, 'observations' => 'Not exposed',
        ];
    }

    /**
     * @param  list<mixed>  $customers
     * @return array{object: string, data: list<mixed>, totalCount: int, hasMore: bool, limit: int, offset: int}
     */
    private static function listing(array $customers, ?int $total = null, bool $hasMore = false): array
    {
        return [
            'object' => 'list', 'data' => $customers, 'totalCount' => $total ?? count($customers),
            'hasMore' => $hasMore, 'limit' => 2, 'offset' => 0,
        ];
    }
}
