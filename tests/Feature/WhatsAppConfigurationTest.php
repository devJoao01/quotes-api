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

    #[DataProvider('invalidConfiguration')]
    public function test_missing_or_invalid_configuration_fails_before_any_request(string $key, mixed $value): void
    {
        config(['services.whatsapp.'.$key => $value]);

        try {
            Http::whatsapp();
            $this->fail('Expected invalid configuration to be rejected.');
        } catch (LogicException $exception) {
            $this->assertStringNotContainsString('fake-whatsapp-token', $exception->getMessage());
            Http::assertNothingSent();
        }
    }

    public static function invalidConfiguration(): array
    {
        return [
            'missing token' => ['access_token', null],
            'blank token' => ['access_token', ' '],
            'missing phone' => ['phone_number_id', null],
            'phone is not ID' => ['phone_number_id', '+55 42 99999-9999'],
            'missing version' => ['graph_version', null],
            'version is not a path' => ['graph_version', 'v23.0/other'],
        ];
    }
}
