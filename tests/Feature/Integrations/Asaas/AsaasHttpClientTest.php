<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations\Asaas;

use App\Integrations\Asaas\Exceptions\AsaasRequestException;
use App\Integrations\Asaas\Services\AsaasHttpClient;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AsaasHttpClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_transport_does_not_infer_not_found_policy_from_operation_name(): void
    {
        Http::fake(['*' => Http::response([], 404)]);
        $client = $this->client();

        $this->assertTrue($client->get('payments/pay_test', 'custom_lookup', allowNotFound: true)->notFound());
        try {
            $client->get('payments/pay_test', 'find_payment');
            $this->fail('Not found must be rejected unless explicitly allowed.');
        } catch (AsaasRequestException $exception) {
            $this->assertSame('rejected', $exception->category);
            $this->assertSame(404, $exception->httpStatus);
            $this->assertFalse($exception->outcomeUnknown);
        }
        Http::assertSentCount(2);
    }

    public function test_empty_post_is_still_a_mutation_with_unknown_outcome_on_connection_failure(): void
    {
        $attempts = 0;
        Http::fake(function () use (&$attempts) {
            $attempts++;

            return Http::failedConnection();
        });

        try {
            $this->client()->post('payments', 'custom_create', []);
            $this->fail('Expected connection failure.');
        } catch (AsaasRequestException $exception) {
            $this->assertSame('custom_create', $exception->operation);
            $this->assertSame('connection', $exception->category);
            $this->assertTrue($exception->outcomeUnknown);
            $this->assertNull($exception->getPrevious());
        }
        $this->assertSame(1, $attempts);
    }

    public function test_provider_error_metadata_is_filtered_without_retaining_response_messages(): void
    {
        Http::fake(['*' => Http::response(['errors' => [
            ['code' => 'invalid_object', 'description' => 'private provider message'],
            ['code' => 'invalid_object'], ['code' => 'bad/code'], ['code' => ['invalid']], 'malformed',
        ]], 400)]);

        try {
            $this->client()->post('payments', 'custom_create', []);
            $this->fail('Expected provider rejection.');
        } catch (AsaasRequestException $exception) {
            $this->assertSame(['invalid_object'], $exception->providerErrorCodes);
            $this->assertFalse($exception->outcomeUnknown);
            $this->assertStringNotContainsString('private provider message', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
        Http::assertSentCount(1);
    }

    private function client(): AsaasHttpClient
    {
        return new AsaasHttpClient(Http::baseUrl('https://example.test/v3/')->asJson()->withoutRedirecting());
    }
}
