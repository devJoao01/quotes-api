<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use App\Integrations\Asaas\Account\Models\AsaasAccount;
use App\Integrations\Asaas\Exceptions\AsaasRequestException;
use App\Integrations\Asaas\Payment\Contracts\PaymentGatewayContract;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AsaasPaymentLookupTest extends TestCase
{
    private const string REFERENCE = '14d68e83-6f7a-4f6d-a6ba-389f56251d94';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.asaas' => [
            'base_url' => 'https://api-sandbox.asaas.com/v3', 'api_key' => 'fake-global-key',
            'user_agent' => 'ServiceQuotesAPI', 'connect_timeout' => 5, 'timeout' => 20,
        ]]);
    }

    public function test_single_match_uses_filtered_get_and_existing_payment_format(): void
    {
        Http::fake(['*' => Http::response(self::listing([self::payment()]))]);

        $this->assertSame([
            'external_id' => 'pay_0_test123', 'customer_external_id' => 'cus_test123',
            'external_reference' => self::REFERENCE, 'amount_cents' => 29,
            'due_date' => '2027-01-15', 'description' => null, 'billing_type' => 'PIX',
            'payment_status' => 'CONFIRMED', 'invoice_url' => 'https://example.test/invoice', 'deleted' => false,
        ], $this->gateway()->findByReference(self::REFERENCE));
        $this->assertLookupSentOnce();
    }

    public function test_empty_consistent_list_returns_null(): void
    {
        Http::fake(['*' => Http::response(self::listing([]))]);

        $this->assertNull($this->gateway()->findByReference(self::REFERENCE));
        $this->assertLookupSentOnce();
    }

    #[DataProvider('invalidReferences')]
    public function test_invalid_reference_never_sends_http(string $reference): void
    {
        try {
            $this->gateway()->findByReference($reference);
            $this->fail('Expected invalid reference.');
        } catch (InvalidArgumentException) {
            Http::assertNothingSent();
        }
    }

    public static function invalidReferences(): array
    {
        return [[''], ['invalid'], ['../payments'], [self::REFERENCE.'&limit=1'],
            [' '.self::REFERENCE], [self::REFERENCE."\n"]];
    }

    #[DataProvider('invalidListings')]
    public function test_ambiguous_malformed_or_inconsistent_lists_are_rejected(mixed $body): void
    {
        Http::fake(['*' => Http::response($body)]);

        try {
            $this->gateway()->findByReference(self::REFERENCE);
            $this->fail('Expected invalid list response.');
        } catch (AsaasRequestException $exception) {
            $this->assertSafeFailure($exception, 'invalid_response', 200);
        }
        $this->assertLookupSentOnce();
    }

    public static function invalidListings(): array
    {
        $one = self::listing([self::payment()]);
        $cases = [
            'two matches' => [self::listing([self::payment(), self::payment()])],
            'more pages' => [[...$one, 'hasMore' => true]],
            'total indicates duplicates' => [[...$one, 'totalCount' => 2]],
            'empty with more pages' => [[...self::listing([]), 'hasMore' => true]],
            'empty with nonzero total' => [[...self::listing([]), 'totalCount' => 1]],
            'one with zero total' => [[...$one, 'totalCount' => 0]],
            'string count' => [[...$one, 'totalCount' => '1']],
            'negative count' => [[...$one, 'totalCount' => -1]],
            'numeric boolean' => [[...$one, 'hasMore' => 0]],
            'wrong object' => [[...$one, 'object' => 'payment']],
            'wrong offset' => [[...$one, 'offset' => 1]],
            'wrong limit' => [[...$one, 'limit' => 100]],
            'not a list' => [[...$one, 'data' => ['payment' => self::payment()]]],
            'scalar item' => [self::listing(['bad'])],
            'null item' => [self::listing([null])],
            'empty item' => [self::listing([[]])],
            'html' => ['<html>invalid</html>'],
            'empty body' => [[]],
        ];
        foreach (['object', 'data', 'hasMore', 'totalCount', 'limit', 'offset'] as $field) {
            $missing = $one;
            unset($missing[$field]);
            $cases['missing '.$field] = [$missing];
        }
        foreach ([
            'externalReference' => null, 'id' => 'invalid', 'value' => 0.001,
            'customer' => 'invalid', 'billingType' => 'BOLETO', 'status' => 'UNKNOWN',
            'dueDate' => '2027-02-30', 'deleted' => 'false', 'invoiceUrl' => 'http://example.test',
        ] as $field => $value) {
            $cases['invalid payment '.$field] = [self::listing([[...self::payment(), $field => $value]])];
        }
        $cases['different reference'] = [self::listing([[...self::payment(), 'externalReference' => '24d68e83-6f7a-4f6d-a6ba-389f56251d94']])];
        $cases['case differs'] = [self::listing([[...self::payment(), 'externalReference' => strtoupper(self::REFERENCE)]])];
        $payment = self::payment();
        unset($payment['externalReference']);
        $cases['missing echoed reference'] = [self::listing([$payment])];

        return $cases;
    }

    #[DataProvider('failures')]
    public function test_provider_failures_are_safe_and_never_retried(?int $status, string $category): void
    {
        $attempts = 0;
        Http::fake(function () use ($status, &$attempts) {
            $attempts++;

            return $status === null ? Http::failedConnection('fake-account-key') : Http::response([
                'errors' => [['code' => 'lookup_failed', 'description' => 'fake-account-key']],
            ], $status);
        });

        try {
            $this->gateway()->findByReference(self::REFERENCE);
            $this->fail('Expected provider failure.');
        } catch (AsaasRequestException $exception) {
            $this->assertSafeFailure($exception, $category, $status);
        }
        $this->assertSame(1, $attempts);
        if ($status !== null) {
            $this->assertLookupSentOnce();
        }
    }

    public static function failures(): array
    {
        return [[404, 'rejected'], [401, 'authentication'], [429, 'rate_limited'],
            [503, 'unavailable'], [504, 'timeout'], [null, 'connection']];
    }

    private function assertLookupSentOnce(): void
    {
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api-sandbox.asaas.com/v3/payments?externalReference='.self::REFERENCE.'&limit=2'
            && $request->body() === '' && $request->hasHeader('access_token', 'fake-account-key'));
    }

    private function assertSafeFailure(AsaasRequestException $exception, string $category, ?int $status): void
    {
        $this->assertSame('find_payment_by_reference', $exception->operation);
        $this->assertSame($category, $exception->category);
        $this->assertSame($status, $exception->httpStatus);
        $this->assertFalse($exception->outcomeUnknown);
        $this->assertNull($exception->getPrevious());
        $this->assertStringNotContainsString('fake-account-key', $exception->getMessage());
        $this->assertStringNotContainsString(self::REFERENCE, $exception->getMessage());
    }

    private function gateway(): PaymentGatewayContract
    {
        $account = AsaasAccount::factory()->make([
            'user_id' => 1, 'api_key' => 'fake-account-key', 'environment' => 'sandbox',
        ]);
        $this->assertFalse($account->exists);

        return $this->app->makeWith(PaymentGatewayContract::class, ['account' => $account]);
    }

    /** @return array<string, mixed> */
    private static function payment(): array
    {
        return ['id' => 'pay_0_test123', 'customer' => 'cus_test123', 'value' => 0.29,
            'dueDate' => '2027-01-15', 'externalReference' => self::REFERENCE, 'billingType' => 'PIX',
            'status' => 'CONFIRMED', 'deleted' => false, 'invoiceUrl' => 'https://example.test/invoice',
            'extra' => 'discard'];
    }

    /**
     * @param  list<mixed>  $payments
     * @return array{object: string, data: list<mixed>, hasMore: bool, totalCount: int, limit: int, offset: int}
     */
    private static function listing(array $payments): array
    {
        return ['object' => 'list', 'data' => $payments, 'hasMore' => false,
            'totalCount' => count($payments), 'limit' => 2, 'offset' => 0];
    }
}
