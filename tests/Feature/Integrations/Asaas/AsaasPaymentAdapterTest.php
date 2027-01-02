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

class AsaasPaymentAdapterTest extends TestCase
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

    #[DataProvider('amounts')]
    public function test_create_translates_and_filters_input_and_output(int $amount): void
    {
        Http::fake(['*' => Http::response($this->payment($amount))]);
        $result = $this->gateway()->create([...$this->input($amount), 'access_token' => 'discard', 'billingType' => 'BOLETO']);
        $this->assertSame([
            'external_id' => 'pay_test123', 'customer_external_id' => 'cus_test123',
            'external_reference' => $this->input()['external_reference'], 'amount_cents' => $amount,
            'due_date' => '2027-01-15', 'description' => null, 'billing_type' => 'PIX',
            'payment_status' => 'PENDING', 'invoice_url' => 'https://example.test/invoice', 'deleted' => false,
        ], $result);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://api-sandbox.asaas.com/v3/payments'
            && $request->hasHeader('access_token', 'fake-account-key')
            && $request->data() === ['customer' => 'cus_test123', 'billingType' => 'PIX', 'value' => $amount / 100,
                'dueDate' => '2027-01-15', 'externalReference' => $this->input()['external_reference']]);
        Http::assertSentCount(1);
    }

    public function test_payment_ids_with_additional_underscores_support_creation_lookup_and_qr(): void
    {
        $id = 'pay_0_sandbox123';
        Http::fakeSequence()
            ->push([...$this->payment(), 'id' => $id])
            ->push([...$this->payment(), 'id' => $id])
            ->push(['encodedImage' => 'aW1hZ2U=', 'payload' => 'pix-copy-paste', 'expirationDate' => '2027-01-15 23:59:59']);

        $gateway = $this->gateway();
        $this->assertSame($id, $gateway->create($this->input())['external_id']);
        $this->assertSame($id, $gateway->find($id)['external_id']);
        $this->assertSame('pix-copy-paste', $gateway->pixQrCode($id)['payload']);
        Http::assertSentCount(3);
    }

    public static function amounts(): array
    {
        return [[29], [1], [999999999999]];
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_input_is_rejected_before_http(array $changes): void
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
        return [[['amount_cents' => 0]], [['amount_cents' => 1000000000000]], [['amount_cents' => '29']],
            [['amount_cents' => 29.0]], [['amount_cents' => true]], [['customer_external_id' => '../customers']],
            [['due_date' => '2027-02-30']], [['external_reference' => 'invalid']], [['description' => str_repeat('a', 501)]]];
    }

    #[DataProvider('unsafeIds')]
    public function test_unsafe_ids_never_send_http(string $id): void
    {
        foreach (['find', 'pixQrCode'] as $method) {
            try {
                $this->gateway()->{$method}($id);
                $this->fail('Expected invalid ID.');
            } catch (InvalidArgumentException) {
                Http::assertNothingSent();
            }
        }
    }

    public static function unsafeIds(): array
    {
        return [[''], ['pay_'], ['cus_test123'], ['../payments'], ['https://example.test'],
            ['//example.test'], ['pay_a/b'], ['pay_a?x=1'], ['pay_a#x'], ['pay_a%2Fb']];
    }

    public function test_find_uses_get_and_rejects_a_different_returned_id(): void
    {
        Http::fake(['*' => Http::response($this->payment())]);
        $this->assertSame(29, $this->gateway()->find('pay_test123')['amount_cents']);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api-sandbox.asaas.com/v3/payments/pay_test123' && $request->body() === '');
        Http::assertSentCount(1);
        $this->expectException(AsaasRequestException::class);
        $this->gateway()->find('pay_other');
    }

    public function test_only_find_returns_null_on_404(): void
    {
        Http::fake(['*' => Http::response([], 404)]);
        $this->assertNull($this->gateway()->find('pay_test123'));
        foreach (['create', 'pixQrCode'] as $method) {
            try {
                $this->gateway()->{$method}($method === 'create' ? $this->input() : 'pay_test123');
                $this->fail('Expected provider failure.');
            } catch (AsaasRequestException $exception) {
                $this->assertSame(404, $exception->httpStatus);
                $this->assertFalse($exception->outcomeUnknown);
            }
        }
        Http::assertSentCount(3);
    }

    #[DataProvider('failures')]
    public function test_errors_have_safe_metadata_and_no_retry(?int $status, string $category, bool $unknown): void
    {
        $attempts = 0;
        Http::fake(function () use ($status, &$attempts) {
            $attempts++;

            return $status === null ? Http::failedConnection() : Http::response([
                'errors' => [['code' => 'invalid_object', 'description' => 'fake-account-key']],
            ], $status, ['Retry-After' => '30']);
        });
        foreach (['create' => 'create_payment', 'find' => 'find_payment', 'pixQrCode' => 'pix_qr_code'] as $method => $operation) {
            try {
                $this->gateway()->{$method}($method === 'create' ? $this->input() : 'pay_test123');
                $this->fail('Expected provider failure.');
            } catch (AsaasRequestException $exception) {
                $this->assertSame($operation, $exception->operation);
                $this->assertSame($category, $exception->category);
                $this->assertSame($status, $exception->httpStatus);
                $this->assertSame($method === 'create' && $unknown, $exception->outcomeUnknown);
                $this->assertSame($status === 429 ? 30 : null, $exception->retryAfter);
                $this->assertNull($exception->getPrevious());
                $this->assertStringNotContainsString('fake-account-key', $exception->getMessage().json_encode(get_object_vars($exception)));
            }
        }
        $this->assertSame(3, $attempts);
    }

    public static function failures(): array
    {
        return [[400, 'rejected', false], [401, 'authentication', false], [403, 'authentication', false],
            [429, 'rate_limited', false], [408, 'timeout', true], [503, 'unavailable', true],
            [504, 'timeout', true], [302, 'unexpected_status', true], [null, 'connection', true]];
    }

    #[DataProvider('retryHeaders')]
    public function test_retry_after_accepts_only_bounded_digits(string $header, ?int $expected): void
    {
        Http::fake(['*' => Http::response([], 429, ['Retry-After' => $header])]);
        try {
            $this->gateway()->find('pay_test123');
            $this->fail('Expected rate limit.');
        } catch (AsaasRequestException $exception) {
            $this->assertSame($expected, $exception->retryAfter);
        }
        Http::assertSentCount(1);
    }

    public static function retryHeaders(): array
    {
        return [['1', 1], ['3600', 3600], ['0', null], ['3601', null], ['+30', null],
            [' 30', 30], ['30.0', null], ['tomorrow', null]];
    }

    #[DataProvider('invalidPayments')]
    public function test_inconsistent_post_success_marks_outcome_unknown(array $changes): void
    {
        Http::fake(['*' => Http::response([...$this->payment(), ...$changes])]);
        try {
            $this->gateway()->create($this->input());
            $this->fail('Expected invalid response.');
        } catch (AsaasRequestException $exception) {
            $this->assertSame('create_payment', $exception->operation);
            $this->assertSame('invalid_response', $exception->category);
            $this->assertTrue($exception->outcomeUnknown);
        }
        Http::assertSentCount(1);
    }

    public static function invalidPayments(): array
    {
        return [[['id' => null]], [['customer' => 'cus_other']], [['value' => 0.30]],
            [['dueDate' => '2027-01-16']], [['externalReference' => 'other']], [['deleted' => true]],
            [['billingType' => 'BOLETO']], [['status' => 'UNKNOWN']], [['status' => null]], [['invoiceUrl' => 'http://example.test']]];
    }

    #[DataProvider('invalidAmounts')]
    public function test_find_rejects_invalid_provider_amounts(mixed $amount): void
    {
        Http::fake(['*' => Http::response([...$this->payment(), 'value' => $amount])]);
        try {
            $this->gateway()->find('pay_test123');
            $this->fail('Expected invalid provider amount.');
        } catch (AsaasRequestException $exception) {
            $this->assertSame('invalid_response', $exception->category);
            $this->assertFalse($exception->outcomeUnknown);
        }
        Http::assertSentCount(1);
    }

    public static function invalidAmounts(): array
    {
        return [[0], [-1], [0.001], [10000000000], ['1e2'], [null], [true], [[]]];
    }

    public function test_confirmation_status_is_preserved_without_recording_a_receipt(): void
    {
        Http::fake(['*' => Http::response([...$this->payment(), 'status' => 'CONFIRMED'])]);

        $this->assertSame('CONFIRMED', $this->gateway()->find('pay_test123')['payment_status']);
        Http::assertSentCount(1);
    }

    #[DataProvider('qrResponses')]
    public function test_qr_shape_date_base64_and_filtered_output(mixed $body, bool $valid): void
    {
        Http::fake(['*' => Http::response($body)]);
        try {
            $result = $this->gateway()->pixQrCode('pay_test123');
            $this->assertTrue($valid, 'Expected invalid QR response.');
            $this->assertSame(['encoded_image' => 'aW1hZ2U=', 'payload' => 'pix-copy-paste', 'expires_at' => '2027-01-15 23:59:59'], $result);
        } catch (AsaasRequestException $exception) {
            $this->assertFalse($valid);
            $this->assertSame('pix_qr_code', $exception->operation);
            $this->assertSame('invalid_response', $exception->category);
            $this->assertFalse($exception->outcomeUnknown);
        }
        Http::assertSent(fn (Request $request): bool => $request->method() === 'GET'
            && $request->url() === 'https://api-sandbox.asaas.com/v3/payments/pay_test123/pixQrCode' && $request->body() === '');
        Http::assertSentCount(1);
    }

    public static function qrResponses(): array
    {
        $valid = ['encodedImage' => 'aW1hZ2U=', 'payload' => 'pix-copy-paste', 'expirationDate' => '2027-01-15 23:59:59'];

        return [[$valid + ['extra' => 'discard'], true], [[], false], [[$valid], false], ['<html>invalid</html>', false],
            [[...$valid, 'encodedImage' => '%%%'], false], [[...$valid, 'payload' => ''], false],
            [[...$valid, 'expirationDate' => '2027-02-30 23:59:59'], false]];
    }

    private function gateway(): PaymentGatewayContract
    {
        return $this->app->make(PaymentGatewayContract::class, ['account' => AsaasAccount::factory()->make([
            'user_id' => 1, 'api_key' => 'fake-account-key', 'environment' => 'sandbox',
        ])]);
    }

    private function input(int $amount = 29): array
    {
        return ['customer_external_id' => 'cus_test123', 'amount_cents' => $amount, 'due_date' => '2027-01-15',
            'external_reference' => '14d68e83-6f7a-4f6d-a6ba-389f56251d94'];
    }

    private function payment(int $amount = 29): array
    {
        return ['id' => 'pay_test123', 'customer' => 'cus_test123', 'value' => $amount / 100, 'dueDate' => '2027-01-15',
            'externalReference' => $this->input()['external_reference'], 'description' => null, 'billingType' => 'PIX',
            'status' => 'PENDING', 'invoiceUrl' => 'https://example.test/invoice', 'deleted' => false];
    }
}
