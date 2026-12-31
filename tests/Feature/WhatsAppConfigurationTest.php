<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WhatsAppConfigurationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['services.whatsapp' => [
            'access_token' => 'fake-whatsapp-token',
            'phone_number_id' => '123456789',
            'graph_version' => 'v23.0',
        ]]);
    }

    public function test_client_is_configured_and_sends_only_a_faked_request(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'fake-message']]])]);
        $client = Http::whatsapp();
        $this->assertInstanceOf(PendingRequest::class, $client);
        $options = $client->getOptions();
        $this->assertSame(5, $options['connect_timeout']);
        $this->assertSame(15, $options['timeout']);
        $this->assertFalse($options['allow_redirects']);
        $response = $client->post('messages', ['messaging_product' => 'whatsapp']);
        $this->assertSame('fake-message', $response->json('messages.0.id'));
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://graph.facebook.com/v23.0/123456789/messages'
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Bearer fake-whatsapp-token')
            && $request->hasHeader('Accept', 'application/json')
            && $request->hasHeader('Content-Type', 'application/json')
            && $request['messaging_product'] === 'whatsapp');
        Http::assertSentCount(1);
    }

    public function test_each_client_has_independent_headers(): void
    {
        Http::fake();
        $first = Http::whatsapp()->withHeaders(['X-Test' => 'first']);
        $second = Http::whatsapp();
        $this->assertNotSame($first, $second);
        $second->get('messages');
        Http::assertSent(fn (Request $request): bool => ! $request->hasHeader('X-Test'));
    }

    public function test_unconfigured_integration_does_not_prevent_application_boot(): void
    {
        config(['services.whatsapp' => []]);
        $this->assertTrue(Http::hasMacro('whatsapp'));
        $this->assertTrue($this->app->isBooted());
        Http::assertNothingSent();
    }

    public function test_configuration_is_read_again_for_each_client(): void
    {
        $first = Http::whatsapp();
        config(['services.whatsapp.access_token' => null]);

        $this->assertInstanceOf(PendingRequest::class, $first);
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Configure WHATSAPP_ACCESS_TOKEN, WHATSAPP_PHONE_NUMBER_ID and WHATSAPP_GRAPH_VERSION before using WhatsApp.');

        Http::whatsapp();
    }

    public function test_missing_configuration_takes_precedence_over_invalid_format(): void
    {
        config([
            'services.whatsapp.phone_number_id' => 'invalid',
            'services.whatsapp.graph_version' => null,
        ]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Configure WHATSAPP_ACCESS_TOKEN, WHATSAPP_PHONE_NUMBER_ID and WHATSAPP_GRAPH_VERSION before using WhatsApp.');

        Http::whatsapp();
    }

    #[DataProvider('invalidConfiguration')]
    public function test_missing_or_invalid_configuration_fails_before_any_request(string $key, mixed $value, string $message): void
    {
        config(['services.whatsapp.'.$key => $value]);

        try {
            Http::whatsapp();
            $this->fail('Expected invalid configuration to be rejected.');
        } catch (LogicException $exception) {
            $this->assertSame($message, $exception->getMessage());
            $this->assertStringNotContainsString('fake-whatsapp-token', $exception->getMessage());
            Http::assertNothingSent();
        }
    }

    public static function invalidConfiguration(): array
    {
        $missingConfiguration = 'Configure WHATSAPP_ACCESS_TOKEN, WHATSAPP_PHONE_NUMBER_ID and WHATSAPP_GRAPH_VERSION before using WhatsApp.';
        $invalidFormat = 'Invalid WhatsApp Phone Number ID or Graph API version configuration.';

        return [
            'missing token' => ['access_token', null, $missingConfiguration],
            'blank token' => ['access_token', " \t\n\r\0\x0B", $missingConfiguration],
            'numeric token' => ['access_token', 123, $missingConfiguration],
            'array token' => ['access_token', [], $missingConfiguration],
            'missing phone' => ['phone_number_id', null, $missingConfiguration],
            'blank phone' => ['phone_number_id', ' ', $missingConfiguration],
            'numeric phone' => ['phone_number_id', 123456789, $missingConfiguration],
            'phone is not ID' => ['phone_number_id', '+55 42 99999-9999', $invalidFormat],
            'phone has trailing newline' => ['phone_number_id', "123456789\n", $invalidFormat],
            'missing version' => ['graph_version', null, $missingConfiguration],
            'blank version' => ['graph_version', ' ', $missingConfiguration],
            'boolean version' => ['graph_version', false, $missingConfiguration],
            'version is not a path' => ['graph_version', 'v23.0/other', $invalidFormat],
            'version has zero major' => ['graph_version', 'v0.1', $invalidFormat],
            'version has trailing newline' => ['graph_version', "v23.0\n", $invalidFormat],
        ];
    }
}
